<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Tenancy\Models\Tenant;

final class TenantPolicy
{
    public function view(User $user, Tenant $tenant): bool
    {
        return $user->roleInTenant($tenant) !== null;
    }

    public function managePartnerTokens(User $user, Tenant $tenant): bool
    {
        return $user->roleInTenant($tenant)?->canManageTenant() ?? false;
    }

    public function manageCatalog(User $user, Tenant $tenant): bool
    {
        return $user->roleInTenant($tenant)?->canManageCatalog() ?? false;
    }

    public function manageOrders(User $user, Tenant $tenant): bool
    {
        return $user->roleInTenant($tenant)?->canManageOrders() ?? false;
    }
}
