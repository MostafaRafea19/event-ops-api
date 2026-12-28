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

final class ExpireOverdueOrders
{
    public function handle(?CarbonImmutable $now = null, int $batchSize = 100): int
    {
        $cutoff = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $expiredCount = 0;
        $lastId = 0;

        while (true) {
            /** @var list<int> $orderIds */
            $orderIds = Order::query()
                ->where('status', OrderStatus::Pending->value)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $cutoff)
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit($batchSize)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($orderIds === []) {
                break;
            }

            foreach ($orderIds as $orderId) {
                $lastId = $orderId;

                if ($this->expireSingleOrder($orderId, $cutoff)) {
                    $expiredCount++;
                }
            }
        }

        return $expiredCount;
    }

    private function expireSingleOrder(int $orderId, CarbonImmutable $cutoff): bool
    {
        return DB::transaction(static function () use ($orderId, $cutoff): bool {
            /** @var Order|null $order */
            $order = Order::query()
                ->whereKey($orderId)
                ->lockForUpdate()
                ->first();

            if (
                $order === null
                || $order->status !== OrderStatus::Pending
                || $order->expires_at === null
                || $order->expires_at->toImmutable()->utc()->gt($cutoff)
            ) {
                return false;
            }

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

            $order->status->assertCanTransitionTo(OrderStatus::Expired);
            $order->status = OrderStatus::Expired;
            $order->expired_at = Carbon::instance($cutoff);
            $order->save();

            return true;
        });
    }
}
