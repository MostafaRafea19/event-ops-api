<?php

declare(strict_types=1);

use App\Modules\Tenancy\Enums\TenantRole;

it('enforces the tenant role capability matrix', function (
    TenantRole $role,
    bool $manageTenant,
    bool $manageCatalog,
    bool $manageOrders,
    bool $viewOrders,
): void {
    expect($role->canManageTenant())->toBe($manageTenant)
        ->and($role->canManageCatalog())->toBe($manageCatalog)
        ->and($role->canManageOrders())->toBe($manageOrders)
        ->and($role->canViewOrders())->toBe($viewOrders);
})->with([
    'owner' => [TenantRole::Owner, true, true, true, true],
    'admin' => [TenantRole::Admin, true, true, true, true],
    'operator' => [TenantRole::Operator, false, true, true, true],
    'viewer' => [TenantRole::Viewer, false, false, false, true],
]);
