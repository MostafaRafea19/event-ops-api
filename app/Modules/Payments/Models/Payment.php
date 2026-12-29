<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Modules\Ordering\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $order_id
 * @property string $provider
 * @property string|null $provider_payment_id
 * @property PaymentStatus $status
 * @property int $amount_minor
 * @property string $currency
 * @property string|null $checkout_url
 * @property array<string, mixed>|null $raw_payload
 * @property Carbon|null $paid_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tenant $tenant
 * @property-read Order $order
 */
final class Payment extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'order_id',
        'provider',
        'provider_payment_id',
        'status',
        'amount_minor',
        'currency',
        'checkout_url',
        'raw_payload',
        'paid_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'order_id' => 'integer',
            'status' => PaymentStatus::class,
            'amount_minor' => 'integer',
            'raw_payload' => 'array',
            'paid_at' => 'datetime',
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
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
