<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\NotificationSender;
use App\Enums\MessageHandlingOutcome;
use App\Services\EmailMasker;
use App\Services\OrderPaidSchemaValidator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class ProcessOrderPaidMessage
{
    public function __construct(
        private OrderPaidSchemaValidator $validator,
        private EmailMasker $emailMasker,
        private NotificationSender $sender,
    ) {}

    public function handle(string $rawBody, ?CarbonImmutable $now = null): MessageHandlingOutcome
    {
        $event = $this->validator->validate($rawBody);
        $at = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $timestamp = Carbon::instance($at);

        /** @var MessageHandlingOutcome $outcome */
        $outcome = DB::transaction(function () use ($event, $timestamp): MessageHandlingOutcome {
            $inserted = DB::table('processed_messages')->insertOrIgnore([
                'message_id' => $event['message_id'],
                'event_type' => $event['event_type'],
                'processed_at' => $timestamp,
            ]);

            if ($inserted === 0) {
                return MessageHandlingOutcome::Duplicate;
            }

            $data = $event['data'];
            $maskedRecipient = $this->emailMasker->mask($data['customer_email']);

            DB::table('notifications')->insert([
                'message_id' => $event['message_id'],
                'tenant_id' => $event['tenant_id'],
                'order_id' => $data['order_id'],
                'order_number' => $data['order_number'],
                'recipient_masked' => $maskedRecipient,
                'currency' => $data['currency'],
                'total_minor' => $data['total_minor'],
                'channel' => 'log',
                'sent_at' => $timestamp,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

            $this->sender->sendOrderPaid([
                'message_id' => $event['message_id'],
                'tenant_id' => $event['tenant_id'],
                'order_id' => $data['order_id'],
                'order_number' => $data['order_number'],
                'recipient_masked' => $maskedRecipient,
                'currency' => $data['currency'],
                'total_minor' => $data['total_minor'],
                'item_count' => $data['item_count'],
            ]);

            return MessageHandlingOutcome::Processed;
        });

        return $outcome;
    }
}
