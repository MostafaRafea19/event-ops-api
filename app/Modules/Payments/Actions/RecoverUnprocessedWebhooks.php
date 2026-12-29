<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Enums\WebhookEventStatus;
use App\Modules\Payments\Jobs\ProcessWebhookEventJob;
use App\Modules\Payments\Models\WebhookEvent;
use Carbon\CarbonImmutable;

final class RecoverUnprocessedWebhooks
{
    public const int DEFAULT_GRACE_SECONDS = 300;

    public function handle(?CarbonImmutable $now = null, int $graceSeconds = self::DEFAULT_GRACE_SECONDS, int $batchSize = 100): int
    {
        $cutoff = ($now ?? CarbonImmutable::now('UTC'))->utc()->subSeconds($graceSeconds);
        $dispatched = 0;
        $lastId = 0;

        while (true) {
            /** @var list<int> $ids */
            $ids = WebhookEvent::query()
                ->where('status', WebhookEventStatus::Received->value)
                ->where('received_at', '<=', $cutoff)
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit($batchSize)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($ids === []) {
                break;
            }

            foreach ($ids as $id) {
                $lastId = $id;
                ProcessWebhookEventJob::dispatch($id);
                $dispatched++;
            }
        }

        return $dispatched;
    }
}
