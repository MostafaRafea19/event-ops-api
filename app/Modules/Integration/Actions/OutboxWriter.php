<?php

declare(strict_types=1);

namespace App\Modules\Integration\Actions;

use App\Modules\Integration\Enums\OutboxStatus;
use App\Modules\Integration\Models\OutboxMessage;
use App\Modules\Ordering\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final readonly class OutboxWriter
{
    public const string ORDER_PAID_EVENT_TYPE = 'order.paid';

    public const int ORDER_PAID_SCHEMA_VERSION = 1;

    public const string ORDER_PAID_ROUTING_KEY = 'order.paid.v1';

    public function recordOrderPaid(Order $order, CarbonImmutable $occurredAt): OutboxMessage
    {
        $messageId = Str::uuid()->toString();
        $utcOccurredAt = $occurredAt->utc();
        $paidAt = ($order->paid_at?->toImmutable() ?? $utcOccurredAt)->utc();
        $itemCount = (int) $order->items()->sum('quantity');

        $payload = [
            'message_id' => $messageId,
            'event_type' => self::ORDER_PAID_EVENT_TYPE,
            'schema_version' => self::ORDER_PAID_SCHEMA_VERSION,
            'occurred_at' => $utcOccurredAt->toIso8601String(),
            'tenant_id' => $order->tenant_id,
            'data' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'event_id' => $order->event_id,
                'customer_email' => $order->customer_email,
                'currency' => $order->currency,
                'total_minor' => $order->total_minor,
                'paid_at' => $paidAt->toIso8601String(),
                'item_count' => $itemCount,
            ],
        ];

        /** @var OutboxMessage $message */
        $message = OutboxMessage::query()->create([
            'message_id' => $messageId,
            'tenant_id' => $order->tenant_id,
            'aggregate_type' => 'order',
            'aggregate_id' => $order->id,
            'event_type' => self::ORDER_PAID_EVENT_TYPE,
            'schema_version' => self::ORDER_PAID_SCHEMA_VERSION,
            'routing_key' => self::ORDER_PAID_ROUTING_KEY,
            'payload' => $payload,
            'status' => OutboxStatus::Pending,
            'attempts' => 0,
        ]);

        return $message;
    }
}
