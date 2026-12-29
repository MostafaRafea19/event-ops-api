<?php

declare(strict_types=1);

namespace App\Contracts;

interface NotificationSender
{
    /**
     * @param  array{
     *     message_id: string,
     *     tenant_id: int,
     *     order_id: int,
     *     order_number: string,
     *     recipient_masked: string,
     *     currency: string,
     *     total_minor: int,
     *     item_count: int
     * }  $notification
     */
    public function sendOrderPaid(array $notification): void;
}
