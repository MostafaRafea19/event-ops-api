<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Models;

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Models\Tenant;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $event_id
 * @property int $order_id
 * @property int $ticket_type_id
 * @property string $ticket_type_name
 * @property string $currency
 * @property int $quantity
 * @property int $base_unit_price_minor
 * @property int $effective_unit_price_minor
 * @property int $line_subtotal_minor
 * @property int $line_discount_minor
 * @property int $line_total_minor
 * @property array<string, mixed> $pricing_snapshot
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tenant $tenant
 * @property-read Event $event
 * @property-read Order $order
 * @property-read TicketType $ticketType
 */
final class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'event_id',
        'order_id',
        'ticket_type_id',
        'ticket_type_name',
        'currency',
        'quantity',
        'base_unit_price_minor',
        'effective_unit_price_minor',
        'line_subtotal_minor',
        'line_discount_minor',
        'line_total_minor',
        'pricing_snapshot',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'event_id' => 'integer',
            'order_id' => 'integer',
            'ticket_type_id' => 'integer',
            'quantity' => 'integer',
            'base_unit_price_minor' => 'integer',
            'effective_unit_price_minor' => 'integer',
            'line_subtotal_minor' => 'integer',
            'line_discount_minor' => 'integer',
            'line_total_minor' => 'integer',
            'pricing_snapshot' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<TicketType, $this>
     */
    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(TicketType::class);
    }

    protected static function newFactory(): OrderItemFactory
    {
        return OrderItemFactory::new();
    }
}
