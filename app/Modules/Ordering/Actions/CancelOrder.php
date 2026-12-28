<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Actions;

use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class CancelOrder
{
    public function handle(int $tenantId, int $orderId, ?CarbonImmutable $now = null): Order
    {
        $cancelledAt = ($now ?? CarbonImmutable::now('UTC'))->utc();

        return DB::transaction(static function () use ($tenantId, $orderId, $cancelledAt): Order {
            /** @var Order $order */
            $order = Order::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->firstOrFail();

            $order->status->assertCanTransitionTo(OrderStatus::Cancelled);

            $items = $order->items()->orderBy('ticket_type_id')->get();
            $ticketTypeIds = $items->pluck('ticket_type_id')->map(static fn (mixed $id): int => (int) $id)->all();

            if ($ticketTypeIds !== []) {
                /** @var Collection<int, TicketType> $ticketTypes */
                $ticketTypes = TicketType::query()
                    ->where('tenant_id', $order->tenant_id)
                    ->where('event_id', $order->event_id)
                    ->whereIn('id', $ticketTypeIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($items as $item) {
                    /** @var TicketType $ticketType */
                    $ticketType = $ticketTypes->get($item->ticket_type_id);
                    $ticketType->held_quantity -= $item->quantity;
                    $ticketType->save();
                }
            }

            $order->status = OrderStatus::Cancelled;
            $order->cancelled_at = Carbon::instance($cancelledAt);
            $order->save();

            return $order->load('items');
        });
    }
}
