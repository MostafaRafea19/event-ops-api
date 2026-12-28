<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Catalog\Enums\PriceRuleType;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\PriceRule;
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
        return [
            'tenant_id' => Tenant::factory(),
            'event_id' => Event::factory(),
            'ticket_type_id' => null,
            'type' => PriceRuleType::EarlyBird,
            'name' => 'Early Bird',
            'code' => null,
            'override_price_minor' => 3500,
            'discount_percent' => null,
            'starts_at' => Carbon::now('UTC')->subDay(),
            'ends_at' => Carbon::now('UTC')->addDays(7),
            'is_active' => true,
        ];
    }

    public function promo(string $code = 'PROMO10', int $percent = 10): static
    {
        return $this->state(fn (): array => [
            'type' => PriceRuleType::PercentagePromo,
            'name' => "Promo {$code}",
            'code' => strtoupper($code),
            'override_price_minor' => null,
            'discount_percent' => $percent,
            'starts_at' => null,
            'ends_at' => null,
        ]);
    }
}
