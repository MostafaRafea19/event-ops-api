<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Actions;

use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Models\Order;
use LogicException;

final readonly class PlaceOrderHold
{
    public const int HOLD_TTL_MINUTES = 10;

    public function handle(PlaceOrderHoldInput $input): Order
    {
        throw new LogicException('PlaceOrderHold::handle() is not implemented yet.');
    }
}
