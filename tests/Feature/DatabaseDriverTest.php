<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('runs tests against the configured database driver without phpunit.xml overriding it', function (): void {
    $expectedDriver = getenv('DB_CONNECTION') ?: config('database.default');

    expect(DB::getDriverName())->toBe($expectedDriver)
        ->and(in_array(DB::getDriverName(), ['mysql', 'pgsql'], true))->toBeTrue();
});
