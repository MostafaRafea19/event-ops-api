<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Actions\ProcessWebhookEvent;
use App\Modules\Payments\Enums\WebhookEventStatus;
use App\Modules\Payments\Models\WebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProcessWebhookEventJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 4;

    public function __construct(
        public readonly int $webhookEventId,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 120];
    }

    public function handle(ProcessWebhookEvent $action): void
    {
        $action->handle($this->webhookEventId);
    }

    public function failed(?Throwable $exception): void
    {
        WebhookEvent::query()
            ->whereKey($this->webhookEventId)
            ->where('status', '!=', WebhookEventStatus::Processed->value)
            ->update([
                'status' => WebhookEventStatus::Failed->value,
                'attempts' => DB::raw('attempts + 1'),
                'last_error' => $exception !== null ? mb_substr($exception->getMessage(), 0, 2000) : 'Job failed.',
            ]);
    }
}
