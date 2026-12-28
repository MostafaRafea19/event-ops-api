<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Actions;

use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Models\Order;
use Illuminate\Database\Eloquent\Collection;

final class ReleaseHeldStock
{
    public function release(Order $order): void
    {
        $items = $order->items()->orderBy('ticket_type_id')->get();
        $ticketTypeIds = $items->pluck('ticket_type_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($ticketTypeIds === []) {
            return;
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

        foreach ($items as $item) {
            /** @var TicketType $ticketType */
            $ticketType = $ticketTypes->get($item->ticket_type_id);
            $ticketType->held_quantity -= $item->quantity;
            $ticketType->save();
        }
    }
}
