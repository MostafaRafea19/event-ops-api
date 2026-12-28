<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Models\Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateEvent
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Event $event, array $data): Event
    {
        return DB::transaction(static function () use ($event, $data): Event {
            /** @var Event $locked */
            $locked = Event::query()
                ->where('tenant_id', $event->tenant_id)
                ->whereKey($event->id)
                ->lockForUpdate()
                ->firstOrFail();

            $startsAt = isset($data['starts_at'])
                ? CarbonImmutable::parse((string) $data['starts_at'])->utc()
                : $locked->starts_at->toImmutable()->utc();

            $endsAt = isset($data['ends_at'])
                ? CarbonImmutable::parse((string) $data['ends_at'])->utc()
                : $locked->ends_at->toImmutable()->utc();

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
                if ($newCurrency !== $locked->currency && $locked->ticketTypes()->exists()) {
                    throw ValidationException::withMessages([
                        'currency' => ['Event currency cannot be changed after ticket types have been created.'],
                    ]);
                }

                $attributes['currency'] = $newCurrency;
            }

            $locked->fill($attributes)->save();

            return $locked->refresh();
        });
    }
}
