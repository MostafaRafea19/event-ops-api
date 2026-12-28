<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Enums;

enum TenantRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Operator = 'operator';
    case Viewer = 'viewer';

    public function canManageTenant(): bool
    {
        return match ($this) {
            self::Owner, self::Admin => true,
            self::Operator, self::Viewer => false,
        };
    }

    public function canManageCatalog(): bool
    {
        return match ($this) {
            self::Owner, self::Admin, self::Operator => true,
            self::Viewer => false,
        };
    }

    public function canManageOrders(): bool
    {
        return match ($this) {
            self::Owner, self::Admin, self::Operator => true,
            self::Viewer => false,
        };
    }

    public function canViewOrders(): bool
    {
        return true;
    }
}
