<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\NotificationSender;
use Illuminate\Support\Facades\Log;

final readonly class LogNotificationSender implements NotificationSender
{
    public function sendOrderPaid(array $notification): void
    {
        Log::info('order.paid notification dispatched', [
            'message_id' => $notification['message_id'],
            'tenant_id' => $notification['tenant_id'],
            'order_id' => $notification['order_id'],
            'order_number' => $notification['order_number'],
            'recipient' => $notification['recipient_masked'],
            'currency' => $notification['currency'],
            'total_minor' => $notification['total_minor'],
            'item_count' => $notification['item_count'],
        ]);
    }
}
