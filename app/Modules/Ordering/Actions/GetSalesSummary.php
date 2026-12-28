<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Actions;

use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\Models\Tenant;

final class GetSalesSummary
{
    /**
     * @return array<string, mixed>
     */
    public function handle(Tenant $tenant, ?int $eventId = null): array
    {
        if ($eventId !== null) {
            $tenant->events()->findOrFail($eventId);
        }

        $ordersQuery = Order::query()
            ->where('tenant_id', $tenant->id)
            ->selectRaw('status, currency, COUNT(*) as order_count, COALESCE(SUM(subtotal_minor), 0) as subtotal_minor, COALESCE(SUM(discount_minor), 0) as discount_minor, COALESCE(SUM(total_minor), 0) as total_minor')
            ->groupBy('status', 'currency');

        $inventoryQuery = TicketType::query()
            ->where('tenant_id', $tenant->id)
            ->selectRaw('COALESCE(SUM(capacity), 0) as capacity, COALESCE(SUM(held_quantity), 0) as held_quantity, COALESCE(SUM(sold_quantity), 0) as sold_quantity');

        if ($eventId !== null) {
            $ordersQuery->where('event_id', $eventId);
            $inventoryQuery->where('event_id', $eventId);
        }

        $orderRows = $ordersQuery->get();
        /** @var object{capacity: int|string, held_quantity: int|string, sold_quantity: int|string}|null $inventoryRow */
        $inventoryRow = $inventoryQuery->first();

        $capacity = (int) ($inventoryRow->capacity ?? 0);
        $held = (int) ($inventoryRow->held_quantity ?? 0);
        $sold = (int) ($inventoryRow->sold_quantity ?? 0);

        return [
            'tenant_id' => $tenant->id,
            'event_id' => $eventId,
            'orders_by_status' => $orderRows->map(static fn (Order $row): array => [
                'status' => $row->status->value,
                'currency' => $row->currency,
                'order_count' => (int) $row->getAttribute('order_count'),
                'subtotal_minor' => (int) $row->getAttribute('subtotal_minor'),
                'discount_minor' => (int) $row->getAttribute('discount_minor'),
                'total_minor' => (int) $row->getAttribute('total_minor'),
            ])->values()->all(),
            'inventory' => [
                'capacity' => $capacity,
                'held_quantity' => $held,
                'sold_quantity' => $sold,
                'available_quantity' => $capacity - $held - $sold,
            ],
        ];
    }
}
