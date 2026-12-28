<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Enums;

enum TokenType: string
{
    case Admin = 'admin';
    case Partner = 'partner';
}
