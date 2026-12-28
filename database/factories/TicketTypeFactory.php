<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TicketType>
 */
final class TicketTypeFactory extends Factory
{
    protected $model = TicketType::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'event_id' => Event::factory(),
            'name' => 'General Admission',
            'base_price_minor' => 5000,
            'currency' => 'USD',
            'capacity' => 100,
            'held_quantity' => 0,
            'sold_quantity' => 0,
            'sales_starts_at' => null,
            'sales_ends_at' => null,
        ];
    }
}
