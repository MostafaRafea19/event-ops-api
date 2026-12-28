<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Models\Event;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class CreateEvent
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Tenant $tenant, array $data): Event
    {
        $title = (string) $data['title'];
        $slug = isset($data['slug']) && is_string($data['slug']) && $data['slug'] !== ''
            ? $data['slug']
            : Str::slug($title);

        $currency = isset($data['currency']) && is_string($data['currency'])
            ? strtoupper($data['currency'])
            : $tenant->default_currency;

        return $tenant->events()->create([
            'title' => $title,
            'slug' => $slug,
            'status' => isset($data['status']) && is_string($data['status'])
                ? EventStatus::from($data['status'])
                : EventStatus::Draft,
            'timezone' => isset($data['timezone']) && is_string($data['timezone']) ? $data['timezone'] : 'UTC',
            'currency' => $currency,
            'starts_at' => CarbonImmutable::parse((string) $data['starts_at'])->utc(),
            'ends_at' => CarbonImmutable::parse((string) $data['ends_at'])->utc(),
        ]);
    }
}
