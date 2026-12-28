<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use Carbon\CarbonImmutable;

final class CreateTicketType
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Event $event, array $data): TicketType
    {
        return $event->ticketTypes()->create([
            'tenant_id' => $event->tenant_id,
            'name' => (string) $data['name'],
            'base_price_minor' => (int) $data['base_price_minor'],
            'currency' => isset($data['currency']) && is_string($data['currency'])
                ? strtoupper($data['currency'])
                : $event->currency,
            'capacity' => (int) $data['capacity'],
            'held_quantity' => 0,
            'sold_quantity' => 0,
            'sales_starts_at' => isset($data['sales_starts_at'])
                ? CarbonImmutable::parse((string) $data['sales_starts_at'])->utc()
                : null,
            'sales_ends_at' => isset($data['sales_ends_at'])
                ? CarbonImmutable::parse((string) $data['sales_ends_at'])->utc()
                : null,
        ]);
    }
}
