<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Catalog\Models\Event;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<Order>
 */
final class OrderFactory extends Factory
{
    protected $model = Order::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'event_id' => Event::factory(),
            'order_number' => 'ORD-'.strtoupper(Str::random(10)),
            'status' => OrderStatus::Pending,
            'customer_email' => fake()->safeEmail(),
            'promo_code' => null,
            'currency' => 'USD',
            'subtotal_minor' => 5000,
            'discount_minor' => 0,
            'total_minor' => 5000,
            'expires_at' => Carbon::now('UTC')->addMinutes(10),
            'paid_at' => null,
            'expired_at' => null,
            'cancelled_at' => null,
        ];
    }
}
