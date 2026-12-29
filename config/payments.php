<?php

declare(strict_types=1);

return [
    'default_provider' => env('PAYMENT_PROVIDER', 'fake'),
    'webhook_secret' => env('PAYMENT_WEBHOOK_SECRET'),
    'webhook_tolerance_seconds' => 300,
];
