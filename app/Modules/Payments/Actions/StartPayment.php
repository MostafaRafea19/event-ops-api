<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Models\Order;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentNotAllowedException;
use App\Modules\Payments\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class StartPayment
{
    public function __construct(
        private PaymentGateway $gateway,
    ) {}

    public function handle(int $tenantId, int $orderId, ?CarbonImmutable $now = null): Payment
    {
        $at = ($now ?? CarbonImmutable::now('UTC'))->utc();

        /** @var array{order: Order, payment: Payment, needs_gateway: bool} $prepared */
        $prepared = DB::transaction(function () use ($tenantId, $orderId, $at): array {
            /** @var Order $order */
            $order = Order::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->total_minor <= 0) {
                throw PaymentNotAllowedException::zeroTotalOrder($order->id);
            }

            if ($order->status !== OrderStatus::Pending) {
                throw PaymentNotAllowedException::orderNotPending($order->id, $order->status->value);
            }

            if ($order->expires_at !== null && $order->expires_at->toImmutable()->utc()->lte($at)) {
                throw PaymentNotAllowedException::orderExpired($order->id);
            }

            /** @var Payment|null $existing */
            $existing = Payment::query()
                ->where('tenant_id', $order->tenant_id)
                ->where('order_id', $order->id)
                ->where('status', PaymentStatus::Pending->value)
                ->first();

            if ($existing !== null) {
                return [
                    'order' => $order,
                    'payment' => $existing,
                    'needs_gateway' => false,
                ];
            }

            /** @var Payment $payment */
            $payment = Payment::query()->create([
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'provider' => $this->gateway->provider(),
                'provider_payment_id' => null,
                'status' => PaymentStatus::Pending,
                'amount_minor' => $order->total_minor,
                'currency' => $order->currency,
                'checkout_url' => null,
                'raw_payload' => null,
            ]);

            return [
                'order' => $order,
                'payment' => $payment,
                'needs_gateway' => true,
            ];
        });

        $payment = $prepared['payment'];
        if (! $prepared['needs_gateway']) {
            return $payment;
        }

        // Call external gateway outside any database transaction or row lock.
        try {
            $intent = $this->gateway->createPaymentIntent($prepared['order']);
        } catch (Throwable $e) {
            $payment->status = PaymentStatus::Failed;
            $payment->save();

            throw $e;
        }

        $payment->provider_payment_id = $intent->providerPaymentId;
        $payment->checkout_url = $intent->checkoutUrl;
        $payment->raw_payload = $intent->rawPayload;
        $payment->save();

        return $payment;
    }
}
