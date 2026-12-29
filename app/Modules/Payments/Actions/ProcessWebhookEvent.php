<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Modules\Catalog\Models\TicketType;
use App\Modules\Integration\Actions\OutboxWriter;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\DTOs\ParsedWebhookEvent;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\WebhookEventStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class ProcessWebhookEvent
{
    public function __construct(
        private PaymentGateway $gateway,
        private OutboxWriter $outboxWriter,
    ) {}

    public function handle(int $webhookEventId, ?CarbonImmutable $now = null): void
    {
        $processedAt = ($now ?? CarbonImmutable::now('UTC'))->utc();

        DB::transaction(function () use ($webhookEventId, $processedAt): void {
            /** @var WebhookEvent $webhookEvent */
            $webhookEvent = WebhookEvent::query()
                ->whereKey($webhookEventId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($webhookEvent->status === WebhookEventStatus::Processed) {
                return;
            }

            $parsed = $this->gateway->parseWebhookEvent($webhookEvent->raw_body);

            /** @var Payment|null $payment */
            $payment = Payment::query()
                ->where('provider', $webhookEvent->provider)
                ->where('provider_payment_id', $parsed->providerPaymentId)
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                throw new RuntimeException("Unknown payment reference [{$parsed->providerPaymentId}] for provider [{$webhookEvent->provider}].");
            }

            /** @var Order $order */
            $order = Order::query()
                ->where('tenant_id', $payment->tenant_id)
                ->whereKey($payment->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            $canApply = $payment->status === PaymentStatus::Pending
                || ($payment->status === PaymentStatus::Failed && $parsed->eventType === 'payment.succeeded');

            if ($canApply) {
                $this->applyPaymentEvent($payment, $order, $parsed, $processedAt);
            }

            $webhookEvent->attempts += 1;
            $webhookEvent->status = WebhookEventStatus::Processed;
            $webhookEvent->processed_at = Carbon::instance($processedAt);
            $webhookEvent->last_error = null;
            $webhookEvent->save();
        });
    }

    private function applyPaymentEvent(
        Payment $payment,
        Order $order,
        ParsedWebhookEvent $parsed,
        CarbonImmutable $processedAt,
    ): void {
        $payment->raw_payload = $parsed->payload;

        if ($parsed->eventType === 'payment.failed') {
            $payment->status = PaymentStatus::Failed;
            $payment->save();

            return;
        }

        if ($parsed->amountMinor !== $order->total_minor || $parsed->currency !== $order->currency) {
            $payment->status = PaymentStatus::ReviewRequired;
            $payment->save();

            return;
        }

        match ($order->status) {
            OrderStatus::Pending => $this->settlePendingOrder($payment, $order, $processedAt),
            OrderStatus::Expired => $this->settleExpiredOrder($payment, $order, $processedAt),
            OrderStatus::Cancelled => $this->flagCancelledOrderForRefund($payment, $order),
            OrderStatus::Paid, OrderStatus::RefundRequired => $this->flagExtraPaymentForRefund($payment),
        };
    }

    private function settlePendingOrder(Payment $payment, Order $order, CarbonImmutable $processedAt): void
    {
        $items = $order->items()->orderBy('ticket_type_id')->get();
        $ticketTypes = $this->lockTicketTypesForOrder($order, $items);

        foreach ($items as $item) {
            /** @var TicketType $ticketType */
            $ticketType = $ticketTypes->get($item->ticket_type_id);
            $ticketType->held_quantity -= $item->quantity;
            $ticketType->sold_quantity += $item->quantity;
            $ticketType->save();
        }

        $order->status->assertCanTransitionTo(OrderStatus::Paid);
        $order->status = OrderStatus::Paid;
        $order->paid_at = Carbon::instance($processedAt);
        $order->save();

        $payment->status = PaymentStatus::Succeeded;
        $payment->paid_at = Carbon::instance($processedAt);
        $payment->save();

        $this->outboxWriter->recordOrderPaid($order, $processedAt);
    }

    private function settleExpiredOrder(Payment $payment, Order $order, CarbonImmutable $processedAt): void
    {
        $items = $order->items()->orderBy('ticket_type_id')->get();
        $ticketTypes = $this->lockTicketTypesForOrder($order, $items);

        $hasEnoughStock = true;
        foreach ($items as $item) {
            /** @var TicketType $ticketType */
            $ticketType = $ticketTypes->get($item->ticket_type_id);
            if ($ticketType->availableQuantity() < $item->quantity) {
                $hasEnoughStock = false;
                break;
            }
        }

        if ($hasEnoughStock) {
            foreach ($items as $item) {
                /** @var TicketType $ticketType */
                $ticketType = $ticketTypes->get($item->ticket_type_id);
                $ticketType->sold_quantity += $item->quantity;
                $ticketType->save();
            }

            $order->status->assertCanTransitionTo(OrderStatus::Paid);
            $order->status = OrderStatus::Paid;
            $order->paid_at = Carbon::instance($processedAt);
            $order->save();

            $payment->status = PaymentStatus::Succeeded;
            $payment->paid_at = Carbon::instance($processedAt);
            $payment->save();

            $this->outboxWriter->recordOrderPaid($order, $processedAt);

            return;
        }

        $order->status->assertCanTransitionTo(OrderStatus::RefundRequired);
        $order->status = OrderStatus::RefundRequired;
        $order->save();

        $payment->status = PaymentStatus::RefundRequired;
        $payment->save();
    }

    private function flagCancelledOrderForRefund(Payment $payment, Order $order): void
    {
        $order->status->assertCanTransitionTo(OrderStatus::RefundRequired);
        $order->status = OrderStatus::RefundRequired;
        $order->save();

        $payment->status = PaymentStatus::RefundRequired;
        $payment->save();
    }

    private function flagExtraPaymentForRefund(Payment $payment): void
    {
        $payment->status = PaymentStatus::RefundRequired;
        $payment->save();
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return Collection<int, TicketType>
     */
    private function lockTicketTypesForOrder(Order $order, Collection $items): Collection
    {
        $ticketTypeIds = $items->pluck('ticket_type_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($ticketTypeIds === []) {
            return new Collection;
        }

        /** @var Collection<int, TicketType> $ticketTypes */
        $ticketTypes = TicketType::query()
            ->where('tenant_id', $order->tenant_id)
            ->where('event_id', $order->event_id)
            ->whereIn('id', $ticketTypeIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        return $ticketTypes;
    }
}
