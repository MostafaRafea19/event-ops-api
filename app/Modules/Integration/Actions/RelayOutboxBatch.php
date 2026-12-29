<?php

declare(strict_types=1);

namespace App\Modules\Integration\Actions;

use App\Modules\Integration\Contracts\MessagePublisher;
use App\Modules\Integration\Enums\OutboxStatus;
use App\Modules\Integration\Models\OutboxMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final readonly class RelayOutboxBatch
{
    public function __construct(
        private MessagePublisher $publisher,
    ) {}

    public function handle(
        int $batchSize = 50,
        int $leaseSeconds = 30,
        ?string $workerId = null,
        ?CarbonImmutable $now = null,
    ): int {
        $at = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $resolvedWorkerId = $workerId ?? 'relay-'.Str::uuid()->toString();

        $claimed = $this->claimBatch($batchSize, $resolvedWorkerId, $leaseSeconds, $at);
        if ($claimed->isEmpty()) {
            return 0;
        }

        $publishedCount = 0;

        // Publish strictly outside any database transaction or row lock.
        foreach ($claimed as $message) {
            try {
                $this->publisher->publish($message);

                OutboxMessage::query()
                    ->whereKey($message->id)
                    ->where('leased_by', $resolvedWorkerId)
                    ->update([
                        'status' => OutboxStatus::Published->value,
                        'published_at' => Carbon::instance($at),
                        'leased_by' => null,
                        'leased_until' => null,
                        'last_error' => null,
                    ]);

                $publishedCount++;
            } catch (Throwable $e) {
                report($e);

                OutboxMessage::query()
                    ->whereKey($message->id)
                    ->where('leased_by', $resolvedWorkerId)
                    ->update([
                        'last_error' => Str::limit($e->getMessage(), 1000),
                    ]);
            }
        }

        return $publishedCount;
    }

    /**
     * Claim up to $batchSize pending rows with FOR UPDATE SKIP LOCKED and a short lease,
     * committing before any broker I/O occurs.
     *
     * @return Collection<int, OutboxMessage>
     */
    public function claimBatch(
        int $batchSize,
        string $workerId,
        int $leaseSeconds,
        CarbonImmutable $now,
    ): Collection {
        $at = $now->utc();
        $leaseUntil = $at->addSeconds($leaseSeconds);

        /** @var Collection<int, OutboxMessage> $rows */
        $rows = DB::transaction(static function () use ($batchSize, $workerId, $at, $leaseUntil): Collection {
            /** @var Collection<int, OutboxMessage> $claimed */
            $claimed = OutboxMessage::query()
                ->where('status', OutboxStatus::Pending->value)
                ->where(static function ($query) use ($at): void {
                    $query->whereNull('leased_until')
                        ->orWhere('leased_until', '<=', Carbon::instance($at));
                })
                ->orderBy('id')
                ->limit($batchSize)
                ->lock('for update skip locked')
                ->get();

            if ($claimed->isEmpty()) {
                return $claimed;
            }

            $ids = $claimed->pluck('id')->all();

            OutboxMessage::query()
                ->whereIn('id', $ids)
                ->update([
                    'leased_by' => $workerId,
                    'leased_until' => Carbon::instance($leaseUntil),
                    'attempts' => DB::raw('attempts + 1'),
                ]);

            foreach ($claimed as $row) {
                $row->leased_by = $workerId;
                $row->leased_until = Carbon::instance($leaseUntil);
                $row->attempts += 1;
            }

            return $claimed;
        });

        return $rows;
    }
}
