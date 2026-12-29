<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Actions;

use App\Modules\Catalog\DTOs\PricedLine;
use App\Modules\Catalog\DTOs\PricingContext;
use App\Modules\Catalog\DTOs\PricingRuleData;
use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Enums\PriceRuleType;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\PriceRule;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Catalog\Pricing\PricingCalculator;
use App\Modules\Integration\Actions\OutboxWriter;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Exceptions\EventNotAvailableException;
use App\Modules\Ordering\Exceptions\InsufficientStockException;
use App\Modules\Ordering\Exceptions\InvalidOrderLineException;
use App\Modules\Ordering\Exceptions\InvalidPromoCodeException;
use App\Modules\Ordering\Exceptions\TicketSalesClosedException;
use App\Modules\Ordering\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final readonly class PlaceOrderHold
{
    public const int HOLD_TTL_MINUTES = 10;

    public function __construct(
        private PricingCalculator $pricingCalculator,
        private OutboxWriter $outboxWriter,
    ) {}

    public function handle(PlaceOrderHoldInput $input): Order
    {
        $this->validateLines($input->lines);

        $now = ($input->now ?? CarbonImmutable::now('UTC'))->utc();
        $normalizedPromoCode = $this->normalizePromoCode($input->promoCode);

        return DB::transaction(function () use ($input, $now, $normalizedPromoCode): Order {
            $event = $this->lockPublishedEvent($input->tenantId, $input->eventId, $now);
            $ticketTypes = $this->lockTicketTypes($event, $input->lines);

            $this->assertSalesWindowsAndStock($input->lines, $ticketTypes, $now);

            $pricedLines = $this->priceLines($event, $input->lines, $ticketTypes, $normalizedPromoCode, $now);
            $subtotalMinor = array_sum(array_map(
                static fn (PricedLine $line): int => $line->lineSubtotalMinor,
                $pricedLines,
            ));
            $discountMinor = array_sum(array_map(
                static fn (PricedLine $line): int => $line->lineDiscountMinor,
                $pricedLines,
            ));
            $totalMinor = $subtotalMinor - $discountMinor;

            $isZeroTotal = $totalMinor === 0;
            $this->reserveInventory($input->lines, $ticketTypes, $isZeroTotal);

            return $this->persistOrder(
                $event,
                $input,
                $ticketTypes,
                $pricedLines,
                $normalizedPromoCode,
                $subtotalMinor,
                $discountMinor,
                $totalMinor,
                $now,
            );
        });
    }

    /**
     * @param  list<OrderLineInput>  $lines
     */
    private function validateLines(array $lines): void
    {
        if ($lines === []) {
            throw InvalidOrderLineException::emptyLines();
        }

        $seen = [];
        foreach ($lines as $line) {
            if ($line->quantity < 1) {
                throw InvalidOrderLineException::nonPositiveQuantity($line->ticketTypeId, $line->quantity);
            }

            if (isset($seen[$line->ticketTypeId])) {
                throw InvalidOrderLineException::duplicateTicketType($line->ticketTypeId);
            }

            $seen[$line->ticketTypeId] = true;
        }
    }

    private function normalizePromoCode(?string $promoCode): ?string
    {
        if ($promoCode === null) {
            return null;
        }

        $trimmed = strtoupper(trim($promoCode));

        return $trimmed !== '' ? $trimmed : null;
    }

    private function lockPublishedEvent(int $tenantId, int $eventId, CarbonImmutable $now): Event
    {
        /** @var Event $event */
        $event = Event::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($eventId)
            ->sharedLock()
            ->firstOrFail();

        if ($event->status !== EventStatus::Published) {
            throw EventNotAvailableException::notPublished($event->id);
        }

        if ($now->gte($event->ends_at->toImmutable()->utc())) {
            throw EventNotAvailableException::ended($event->id);
        }

        return $event;
    }

    /**
     * @param  list<OrderLineInput>  $lines
     * @return Collection<int, TicketType>
     */
    private function lockTicketTypes(Event $event, array $lines): Collection
    {
        $requestedIds = array_map(
            static fn (OrderLineInput $line): int => $line->ticketTypeId,
            $lines,
        );

        /** @var Collection<int, TicketType> $ticketTypes */
        $ticketTypes = TicketType::query()
            ->where('tenant_id', $event->tenant_id)
            ->where('event_id', $event->id)
            ->whereIn('id', $requestedIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($lines as $line) {
            if (! $ticketTypes->has($line->ticketTypeId)) {
                throw InvalidOrderLineException::ticketTypeNotInEvent($line->ticketTypeId, $event->id);
            }
        }

        return $ticketTypes;
    }

    /**
     * @param  list<OrderLineInput>  $lines
     * @param  Collection<int, TicketType>  $ticketTypes
     */
    private function assertSalesWindowsAndStock(array $lines, Collection $ticketTypes, CarbonImmutable $now): void
    {
        foreach ($lines as $line) {
            /** @var TicketType $ticketType */
            $ticketType = $ticketTypes->get($line->ticketTypeId);

            if ($ticketType->sales_starts_at !== null && $now->lt($ticketType->sales_starts_at->toImmutable()->utc())) {
                throw TicketSalesClosedException::forTicketType($ticketType->id);
            }

            if ($ticketType->sales_ends_at !== null && $now->gte($ticketType->sales_ends_at->toImmutable()->utc())) {
                throw TicketSalesClosedException::forTicketType($ticketType->id);
            }

            $available = $ticketType->availableQuantity();
            if ($available < $line->quantity) {
                throw InsufficientStockException::forTicketType($ticketType->id, $line->quantity, $available);
            }
        }
    }

    /**
     * @param  list<OrderLineInput>  $lines
     * @param  Collection<int, TicketType>  $ticketTypes
     * @return array<int, PricedLine>
     */
    private function priceLines(
        Event $event,
        array $lines,
        Collection $ticketTypes,
        ?string $promoCode,
        CarbonImmutable $now,
    ): array {
        /** @var list<PricingRuleData> $rules */
        $rules = $event->priceRules()
            ->where('is_active', true)
            ->get()
            ->map(static fn (PriceRule $rule): PricingRuleData => PricingRuleData::fromModel($rule))
            ->values()
            ->all();

        $pricedLines = [];
        $promoApplied = false;

        foreach ($lines as $line) {
            /** @var TicketType $ticketType */
            $ticketType = $ticketTypes->get($line->ticketTypeId);

            $priced = $this->pricingCalculator->calculate(new PricingContext(
                ticketTypeId: $ticketType->id,
                basePriceMinor: $ticketType->base_price_minor,
                currency: $event->currency,
                quantity: $line->quantity,
                at: $now,
                rules: $rules,
                promoCode: $promoCode,
            ));

            foreach ($priced->appliedRules as $applied) {
                if ($applied['type'] === PriceRuleType::PercentagePromo->value) {
                    $promoApplied = true;
                }
            }

            $pricedLines[$line->ticketTypeId] = $priced;
        }

        if ($promoCode !== null && ! $promoApplied) {
            throw InvalidPromoCodeException::forCode($promoCode);
        }

        return $pricedLines;
    }

    /**
     * @param  list<OrderLineInput>  $lines
     * @param  Collection<int, TicketType>  $ticketTypes
     */
    private function reserveInventory(array $lines, Collection $ticketTypes, bool $isZeroTotal): void
    {
        foreach ($lines as $line) {
            /** @var TicketType $ticketType */
            $ticketType = $ticketTypes->get($line->ticketTypeId);

            if ($isZeroTotal) {
                $ticketType->sold_quantity += $line->quantity;
            } else {
                $ticketType->held_quantity += $line->quantity;
            }

            $ticketType->save();
        }
    }

    /**
     * @param  Collection<int, TicketType>  $ticketTypes
     * @param  array<int, PricedLine>  $pricedLines
     */
    private function persistOrder(
        Event $event,
        PlaceOrderHoldInput $input,
        Collection $ticketTypes,
        array $pricedLines,
        ?string $promoCode,
        int $subtotalMinor,
        int $discountMinor,
        int $totalMinor,
        CarbonImmutable $now,
    ): Order {
        $isZeroTotal = $totalMinor === 0;

        /** @var Order $order */
        $order = Order::query()->create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'order_number' => 'ORD-'.strtoupper(bin2hex(random_bytes(8))),
            'status' => $isZeroTotal ? OrderStatus::Paid : OrderStatus::Pending,
            'customer_email' => $input->customerEmail,
            'promo_code' => $promoCode,
            'currency' => $event->currency,
            'subtotal_minor' => $subtotalMinor,
            'discount_minor' => $discountMinor,
            'total_minor' => $totalMinor,
            'expires_at' => $isZeroTotal ? null : $now->addMinutes(self::HOLD_TTL_MINUTES),
            'paid_at' => $isZeroTotal ? $now : null,
        ]);

        foreach ($input->lines as $line) {
            /** @var TicketType $ticketType */
            $ticketType = $ticketTypes->get($line->ticketTypeId);
            $priced = $pricedLines[$line->ticketTypeId];

            $order->items()->create([
                'tenant_id' => $event->tenant_id,
                'event_id' => $event->id,
                'ticket_type_id' => $ticketType->id,
                'ticket_type_name' => $ticketType->name,
                'currency' => $priced->currency,
                'quantity' => $priced->quantity,
                'base_unit_price_minor' => $priced->baseUnitPriceMinor,
                'effective_unit_price_minor' => $priced->effectiveUnitPriceMinor,
                'line_subtotal_minor' => $priced->lineSubtotalMinor,
                'line_discount_minor' => $priced->lineDiscountMinor,
                'line_total_minor' => $priced->lineTotalMinor,
                'pricing_snapshot' => $priced->toSnapshot(),
            ]);
        }

        if ($isZeroTotal) {
            $this->outboxWriter->recordOrderPaid($order, $now);
        }

        return $order->load('items');
    }
}
