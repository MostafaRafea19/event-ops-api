<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Enums;

enum PriceRuleType: string
{
    case EarlyBird = 'early_bird';
    case PercentagePromo = 'percentage_promo';
}
