<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('matches the live database connection driver to EXPECTED_DB_DRIVER', function (): void {
    $expectedDriver = getenv('EXPECTED_DB_DRIVER');

    expect($expectedDriver)
        ->toBeString('EXPECTED_DB_DRIVER must be set explicitly for test runs.')
        ->not->toBeEmpty('EXPECTED_DB_DRIVER must not be empty.');

    expect(DB::connection()->getDriverName())->toBe($expectedDriver);
});
