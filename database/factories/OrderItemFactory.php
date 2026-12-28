<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
final class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'event_id' => Event::factory(),
            'order_id' => Order::factory(),
            'ticket_type_id' => TicketType::factory(),
            'ticket_type_name' => 'General Admission',
            'currency' => 'USD',
            'quantity' => 1,
            'base_unit_price_minor' => 5000,
            'effective_unit_price_minor' => 5000,
            'line_subtotal_minor' => 5000,
            'line_discount_minor' => 0,
            'line_total_minor' => 5000,
            'pricing_snapshot' => [
                'base_unit_price_minor' => 5000,
                'effective_unit_price_minor' => 5000,
                'quantity' => 1,
                'line_subtotal_minor' => 5000,
                'line_discount_minor' => 0,
                'line_total_minor' => 5000,
                'currency' => 'USD',
                'rounding' => 'integer_half_up',
                'applied_rules' => [],
            ],
        ];
    }
}
