<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Actions;

use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class CancelOrder
{
    public function __construct(
        private ReleaseHeldStock $releaseHeldStock,
    ) {}

    public function handle(int $tenantId, int $orderId, ?CarbonImmutable $now = null): Order
    {
        $cancelledAt = ($now ?? CarbonImmutable::now('UTC'))->utc();

        return DB::transaction(function () use ($tenantId, $orderId, $cancelledAt): Order {
            /** @var Order $order */
            $order = Order::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->firstOrFail();

            $order->status->assertCanTransitionTo(OrderStatus::Cancelled);

            $this->releaseHeldStock->release($order);

            $order->status = OrderStatus::Cancelled;
            $order->cancelled_at = Carbon::instance($cancelledAt);
            $order->save();

            return $order->load('items');
        });
    }
}
