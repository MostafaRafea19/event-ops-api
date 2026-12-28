<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Catalog\Enums\PriceRuleType;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\PriceRule;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<PriceRule>
 */
final class PriceRuleFactory extends Factory
{
    protected $model = PriceRule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $code = 'PROMO'.fake()->unique()->numberBetween(1000, 9999);

        return [
            'tenant_id' => Tenant::factory(),
            'event_id' => Event::factory(),
            'ticket_type_id' => null,
            'type' => PriceRuleType::PercentagePromo,
            'name' => "Promo {$code}",
            'code' => $code,
            'override_price_minor' => null,
            'discount_percent' => 10,
            'starts_at' => null,
            'ends_at' => null,
            'is_active' => true,
        ];
    }

    public function earlyBird(TicketType $ticketType, int $overridePriceMinor = 3500): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $ticketType->tenant_id,
            'event_id' => $ticketType->event_id,
            'ticket_type_id' => $ticketType->id,
            'type' => PriceRuleType::EarlyBird,
            'name' => 'Early Bird',
            'code' => null,
            'override_price_minor' => $overridePriceMinor,
            'discount_percent' => null,
            'starts_at' => Carbon::now('UTC')->subDay(),
            'ends_at' => Carbon::now('UTC')->addDays(7),
        ]);
    }
}
