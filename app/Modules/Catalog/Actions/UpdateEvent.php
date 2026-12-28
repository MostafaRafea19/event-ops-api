<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Models\Event;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class UpdateEvent
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Event $event, array $data): Event
    {
        $startsAt = isset($data['starts_at'])
            ? CarbonImmutable::parse((string) $data['starts_at'])->utc()
            : $event->starts_at->toImmutable()->utc();

        $endsAt = isset($data['ends_at'])
            ? CarbonImmutable::parse((string) $data['ends_at'])->utc()
            : $event->ends_at->toImmutable()->utc();

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => ['The end time must be after the start time.'],
            ]);
        }

        $attributes = [
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ];

        if (array_key_exists('title', $data)) {
            $attributes['title'] = (string) $data['title'];
        }

        if (array_key_exists('slug', $data)) {
            $attributes['slug'] = (string) $data['slug'];
        }

        if (array_key_exists('status', $data)) {
            $attributes['status'] = EventStatus::from((string) $data['status']);
        }

        if (array_key_exists('timezone', $data)) {
            $attributes['timezone'] = (string) $data['timezone'];
        }

        if (array_key_exists('currency', $data)) {
            $newCurrency = strtoupper((string) $data['currency']);
            if ($newCurrency !== $event->currency && $event->ticketTypes()->exists()) {
                throw ValidationException::withMessages([
                    'currency' => ['Event currency cannot be changed after ticket types have been created.'],
                ]);
            }

            $attributes['currency'] = $newCurrency;
        }

        $event->fill($attributes)->save();

        return $event->refresh();
    }
}
