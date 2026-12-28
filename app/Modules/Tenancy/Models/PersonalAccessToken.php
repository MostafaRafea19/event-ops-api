<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\Enums\TokenType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * @property TokenType|null $token_type
 * @property int|null $tenant_id
 * @property int|null $rate_limit_per_minute
 * @property-read Tenant|null $tenant
 */
final class PersonalAccessToken extends SanctumPersonalAccessToken
{
    /** @var list<string> */
    protected $fillable = [
        'token_type',
        'tenant_id',
        'name',
        'token',
        'abilities',
        'rate_limit_per_minute',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token_type' => TokenType::class,
            'abilities' => 'json',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'tenant_id' => 'integer',
            'rate_limit_per_minute' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
