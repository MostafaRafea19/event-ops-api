<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Models;

use App\Modules\Tenancy\Models\PersonalAccessToken;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $token_id
 * @property string $idempotency_key
 * @property string $request_hash
 * @property int|null $order_id
 * @property int $response_status
 * @property array<string, mixed> $response_body
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class IdempotencyKey extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'token_id',
        'idempotency_key',
        'request_hash',
        'order_id',
        'response_status',
        'response_body',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'token_id' => 'integer',
            'order_id' => 'integer',
            'response_status' => 'integer',
            'response_body' => 'array',
            'expires_at' => 'datetime',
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
     * @return BelongsTo<PersonalAccessToken, $this>
     */
    public function token(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'token_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
