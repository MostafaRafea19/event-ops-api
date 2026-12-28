<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Actions;

use App\Modules\Ordering\Models\IdempotencyKey;
use Carbon\CarbonImmutable;

final class PruneExpiredIdempotencyKeys
{
    public function handle(?CarbonImmutable $now = null): int
    {
        $cutoff = ($now ?? CarbonImmutable::now('UTC'))->utc();

        return IdempotencyKey::query()
            ->where('expires_at', '<=', $cutoff)
            ->delete();
    }
}
