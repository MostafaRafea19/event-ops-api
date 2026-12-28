<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function assertCheckConstraintViolation(Closure $callback): void
{
    try {
        // Wrap in a savepoint so PostgreSQL does not abort the outer RefreshDatabase transaction.
        DB::transaction($callback);
        test()->fail('Expected a database CHECK constraint violation, but query succeeded.');
    } catch (QueryException $e) {
        $driver = DB::connection()->getDriverName();
        $sqlState = (string) $e->getCode();
        $driverErrorCode = $e->errorInfo[1] ?? null;

        if ($driver === 'pgsql') {
            expect($sqlState)->toBe('23514');
        } else {
            expect($driverErrorCode)->toBe(3819);
        }
    }
}

it('enforces database CHECK constraints on ticket_types via direct SQL', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 10,
        'held_quantity' => 3,
        'sold_quantity' => 4,
        'base_price_minor' => 2500,
    ]);

    // held + sold > capacity must fail at the database level
    assertCheckConstraintViolation(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['held_quantity' => 7]));

    // lowering capacity below held + sold must fail at the database level
    assertCheckConstraintViolation(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['capacity' => 6]));

    // negative held_quantity must fail
    assertCheckConstraintViolation(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['held_quantity' => -1]));

    // negative sold_quantity must fail
    assertCheckConstraintViolation(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['sold_quantity' => -1]));

    // negative capacity must fail
    assertCheckConstraintViolation(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['capacity' => -1]));

    // negative base_price_minor must fail
    assertCheckConstraintViolation(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['base_price_minor' => -100]));

    // boundary: held + sold === capacity must succeed
    $updated = DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['capacity' => 7]);

    expect($updated)->toBe(1);
});

it('enforces database CHECK constraints on price_rules via direct SQL', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create();

    // discount_percent = 0 must fail
    assertCheckConstraintViolation(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'type' => 'percentage_promo',
        'name' => 'Zero Discount',
        'code' => 'ZERO',
        'discount_percent' => 0,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]));

    // discount_percent = 101 must fail
    assertCheckConstraintViolation(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'type' => 'percentage_promo',
        'name' => 'Over 100 Discount',
        'code' => 'OVER',
        'discount_percent' => 101,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]));

    // negative override_price_minor must fail
    assertCheckConstraintViolation(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'type' => 'early_bird',
        'name' => 'Negative Price',
        'override_price_minor' => -1,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]));
});
