<?php

declare(strict_types=1);

namespace App\Models;

use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * @return BelongsToMany<Tenant, $this>
     */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function roleInTenant(Tenant|int $tenant): ?TenantRole
    {
        $tenantId = $tenant instanceof Tenant ? $tenant->id : $tenant;

        /** @var Tenant|null $membership */
        $membership = $this->tenants()
            ->where('tenants.id', $tenantId)
            ->first();

        if ($membership === null) {
            return null;
        }

        /** @var string|null $role */
        $role = $membership->pivot?->getAttribute('role');

        return is_string($role) ? TenantRole::tryFrom($role) : null;
    }
}
