<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;
use LogicException;

final class TenantContext
{
    private ?Tenant $tenant = null;

    private ?TenantRole $role = null;

    public function set(Tenant $tenant, ?TenantRole $role = null): void
    {
        $this->tenant = $tenant;
        $this->role = $role;
    }

    public function hasTenant(): bool
    {
        return $this->tenant !== null;
    }

    public function tenant(): Tenant
    {
        if ($this->tenant === null) {
            throw new LogicException('Tenant context has not been resolved.');
        }

        return $this->tenant;
    }

    public function id(): int
    {
        return $this->tenant()->id;
    }

    public function role(): ?TenantRole
    {
        return $this->role;
    }

    public function clear(): void
    {
        $this->tenant = null;
        $this->role = null;
    }
}
