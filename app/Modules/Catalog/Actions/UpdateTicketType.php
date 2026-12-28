<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Models\TicketType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateTicketType
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(TicketType $ticketType, array $data): TicketType
    {
        return DB::transaction(static function () use ($ticketType, $data): TicketType {
            /** @var TicketType $locked */
            $locked = TicketType::query()
                ->where('tenant_id', $ticketType->tenant_id)
                ->whereKey($ticketType->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (array_key_exists('capacity', $data)) {
                $newCapacity = (int) $data['capacity'];
                $committed = $locked->held_quantity + $locked->sold_quantity;

                if ($newCapacity < $committed) {
                    throw ValidationException::withMessages([
                        'capacity' => ["Capacity cannot be lower than held + sold ({$committed})."],
                    ]);
                }

                $locked->capacity = $newCapacity;
            }

            if (array_key_exists('name', $data)) {
                $locked->name = (string) $data['name'];
            }

            if (array_key_exists('base_price_minor', $data)) {
                $locked->base_price_minor = (int) $data['base_price_minor'];
            }

            $salesStartsAt = array_key_exists('sales_starts_at', $data)
                ? ($data['sales_starts_at'] !== null ? Carbon::parse((string) $data['sales_starts_at'])->utc() : null)
                : $locked->sales_starts_at?->copy()->utc();

            $salesEndsAt = array_key_exists('sales_ends_at', $data)
                ? ($data['sales_ends_at'] !== null ? Carbon::parse((string) $data['sales_ends_at'])->utc() : null)
                : $locked->sales_ends_at?->copy()->utc();

            if ($salesStartsAt !== null && $salesEndsAt !== null && $salesEndsAt->lessThanOrEqualTo($salesStartsAt)) {
                throw ValidationException::withMessages([
                    'sales_ends_at' => ['The sales end time must be after the sales start time.'],
                ]);
            }

            $locked->sales_starts_at = $salesStartsAt;
            $locked->sales_ends_at = $salesEndsAt;

            $locked->save();

            return $locked->refresh()->load('event');
        });
    }
}
