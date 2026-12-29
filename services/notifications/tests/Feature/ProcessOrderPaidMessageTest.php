<?php

declare(strict_types=1);

use App\Actions\ProcessOrderPaidMessage;
use App\Contracts\NotificationSender;
use App\Enums\MessageHandlingOutcome;
use App\Services\EmailMasker;
use App\Services\OrderPaidSchemaValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function validOrderPaidJson(?string $messageId = null, string $email = 'alice@example.com'): string
{
    return json_encode([
        'message_id' => $messageId ?? Str::uuid()->toString(),
        'event_type' => 'order.paid',
        'schema_version' => 1,
        'occurred_at' => '2026-07-01T12:00:00Z',
        'tenant_id' => 1,
        'data' => [
            'order_id' => 101,
            'order_number' => 'ORD-TEST101',
            'event_id' => 5,
            'customer_email' => $email,
            'currency' => 'USD',
            'total_minor' => 4500,
            'paid_at' => '2026-07-01T12:00:00Z',
            'item_count' => 2,
        ],
    ], JSON_THROW_ON_ERROR);
}

it('saves processed_messages and notifications atomically, logs masked email, and skips duplicates', function (): void {
    $logged = [];
    Log::listen(static function (MessageLogged $event) use (&$logged): void {
        $logged[] = [
            'level' => $event->level,
            'message' => $event->message,
            'context' => $event->context,
        ];
    });

    $messageId = Str::uuid()->toString();
    $raw = validOrderPaidJson($messageId, 'alice@example.com');

    $processor = app(ProcessOrderPaidMessage::class);

    expect($processor->handle($raw))->toBe(MessageHandlingOutcome::Processed);
    expect($processor->handle($raw))->toBe(MessageHandlingOutcome::Duplicate);

    $notificationLogs = array_values(array_filter(
        $logged,
        static fn (array $entry): bool => $entry['message'] === 'order.paid notification dispatched',
    ));

    expect(DB::table('processed_messages')->where('message_id', $messageId)->count())->toBe(1)
        ->and(DB::table('notifications')->where('message_id', $messageId)->count())->toBe(1)
        ->and(DB::table('notifications')->where('message_id', $messageId)->value('recipient_masked'))->toBe('a***e@example.com')
        ->and($notificationLogs)->toHaveCount(1)
        ->and($notificationLogs[0]['context']['recipient'])->toBe('a***e@example.com')
        ->and(json_encode($logged, JSON_THROW_ON_ERROR))->not->toContain('alice@example.com');
});

it('rolls back both processed_messages and notifications on a temporary sender error', function (): void {
    $failingSender = new class implements NotificationSender
    {
        public function sendOrderPaid(array $notification): void
        {
            throw new RuntimeException('Temporary downstream failure');
        }
    };

    $processor = new ProcessOrderPaidMessage(
        new OrderPaidSchemaValidator,
        new EmailMasker,
        $failingSender,
    );

    $messageId = Str::uuid()->toString();

    expect(fn () => $processor->handle(validOrderPaidJson($messageId)))
        ->toThrow(RuntimeException::class, 'Temporary downstream failure');

    expect(DB::table('processed_messages')->where('message_id', $messageId)->count())->toBe(0)
        ->and(DB::table('notifications')->where('message_id', $messageId)->count())->toBe(0);
});
