<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function assertCheckViolationNamed(Closure $callback, string $constraintName): void
{
    try {
        // Wrap in a savepoint so PostgreSQL does not abort the outer RefreshDatabase transaction.
        DB::transaction($callback);
        test()->fail("Expected CHECK constraint [{$constraintName}] violation, but query succeeded.");
    } catch (QueryException $e) {
        $driver = DB::connection()->getDriverName();
        $sqlState = (string) $e->getCode();
        $driverErrorCode = $e->errorInfo[1] ?? null;

        if ($driver === 'pgsql') {
            expect($sqlState)->toBe('23514');
        } else {
            expect($driverErrorCode)->toBe(3819);
        }

        expect($e->getMessage())->toContain($constraintName);
    }
}

function assertForeignKeyViolationNamed(Closure $callback, string $constraintName): void
{
    try {
        DB::transaction($callback);
        test()->fail("Expected FOREIGN KEY constraint [{$constraintName}] violation, but query succeeded.");
    } catch (QueryException $e) {
        $driver = DB::connection()->getDriverName();
        $sqlState = (string) $e->getCode();
        $driverErrorCode = $e->errorInfo[1] ?? null;

        if ($driver === 'pgsql') {
            expect($sqlState)->toBe('23503');
        } else {
            expect($driverErrorCode)->toBe(1452);
        }

        expect($e->getMessage())->toContain($constraintName);
    }
}

it('enforces events_ends_after_starts_chk via direct SQL', function (): void {
    $tenant = Tenant::factory()->create();
    $timestamp = now()->utc()->startOfSecond();

    assertCheckViolationNamed(fn (): bool => DB::table('events')->insert([
        'tenant_id' => $tenant->id,
        'title' => 'Equal Start And End',
        'slug' => 'equal-start-end',
        'status' => 'draft',
        'timezone' => 'UTC',
        'currency' => 'USD',
        'starts_at' => $timestamp,
        'ends_at' => $timestamp,
        'created_at' => $timestamp,
        'updated_at' => $timestamp,
    ]), 'events_ends_after_starts_chk');

    assertCheckViolationNamed(fn (): bool => DB::table('events')->insert([
        'tenant_id' => $tenant->id,
        'title' => 'End Before Start',
        'slug' => 'end-before-start',
        'status' => 'draft',
        'timezone' => 'UTC',
        'currency' => 'USD',
        'starts_at' => $timestamp,
        'ends_at' => $timestamp->copy()->subMinute(),
        'created_at' => $timestamp,
        'updated_at' => $timestamp,
    ]), 'events_ends_after_starts_chk');
});

it('enforces named CHECK constraints on ticket_types via direct SQL', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 10,
        'held_quantity' => 3,
        'sold_quantity' => 4,
        'base_price_minor' => 2500,
    ]);

    assertCheckViolationNamed(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['held_quantity' => 7]), 'ticket_types_inventory_bounds_chk');

    assertCheckViolationNamed(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['capacity' => 6]), 'ticket_types_inventory_bounds_chk');

    assertCheckViolationNamed(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['held_quantity' => -1]), 'ticket_types_held_non_negative_chk');

    assertCheckViolationNamed(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['sold_quantity' => -1]), 'ticket_types_sold_non_negative_chk');

    assertCheckViolationNamed(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['capacity' => -1]), 'ticket_types_capacity_non_negative_chk');

    assertCheckViolationNamed(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['base_price_minor' => -100]), 'ticket_types_base_price_non_negative_chk');

    $ts = now()->utc()->startOfSecond();

    assertCheckViolationNamed(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['sales_starts_at' => $ts, 'sales_ends_at' => $ts]), 'ticket_types_sales_ends_after_starts_chk');

    assertCheckViolationNamed(fn (): int => DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['sales_starts_at' => $ts, 'sales_ends_at' => $ts->copy()->subMinute()]), 'ticket_types_sales_ends_after_starts_chk');

    // boundary: held + sold === capacity must succeed
    $updated = DB::table('ticket_types')
        ->where('id', $ticketType->id)
        ->update(['capacity' => 7]);

    expect($updated)->toBe(1);
});

it('enforces named CHECK constraints on price_rules via direct SQL', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create();
    $now = now()->utc()->startOfSecond();

    // discount_percent bounds
    assertCheckViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'type' => 'percentage_promo',
        'name' => 'Zero Discount',
        'code' => 'ZERO',
        'discount_percent' => 0,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_discount_percent_range_chk');

    assertCheckViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'type' => 'percentage_promo',
        'name' => 'Over 100 Discount',
        'code' => 'OVER',
        'discount_percent' => 101,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_discount_percent_range_chk');

    // negative override price
    assertCheckViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'ticket_type_id' => $ticketType->id,
        'type' => 'early_bird',
        'name' => 'Negative Price',
        'override_price_minor' => -1,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_override_price_non_negative_chk');

    // early_bird requires ticket_type_id and override_price_minor, with no code or discount_percent
    assertCheckViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'ticket_type_id' => null,
        'type' => 'early_bird',
        'name' => 'Early Bird Missing Ticket Type',
        'override_price_minor' => 2500,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_early_bird_fields_chk');

    assertCheckViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'ticket_type_id' => $ticketType->id,
        'type' => 'early_bird',
        'name' => 'Early Bird With Code',
        'code' => 'BADCODE',
        'override_price_minor' => 2500,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_early_bird_fields_chk');

    // percentage_promo requires code and discount_percent, with no override_price_minor
    assertCheckViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'type' => 'percentage_promo',
        'name' => 'Promo With Override',
        'code' => 'BADPROMO',
        'override_price_minor' => 2500,
        'discount_percent' => 10,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_percentage_promo_fields_chk');

    assertCheckViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'type' => 'percentage_promo',
        'name' => 'Promo Missing Code',
        'code' => null,
        'discount_percent' => 10,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_percentage_promo_fields_chk');

    // ends_at > starts_at when both are set
    assertCheckViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'ticket_type_id' => $ticketType->id,
        'type' => 'early_bird',
        'name' => 'Equal Window',
        'override_price_minor' => 2500,
        'starts_at' => $now,
        'ends_at' => $now,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_ends_after_starts_chk');
});

it('enforces composite foreign key ownership constraints via direct SQL', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();

    $eventA = Event::factory()->for($tenantA)->create();
    $eventB = Event::factory()->for($tenantB)->create();
    $ticketTypeB = TicketType::factory()->for($tenantB)->for($eventB)->create();
    $now = now()->utc()->startOfSecond();

    // ticket_types(event_id, tenant_id) -> events(id, tenant_id)
    assertForeignKeyViolationNamed(fn (): bool => DB::table('ticket_types')->insert([
        'tenant_id' => $tenantA->id,
        'event_id' => $eventB->id,
        'name' => 'Cross-Tenant Ticket Type',
        'base_price_minor' => 5000,
        'capacity' => 10,
        'held_quantity' => 0,
        'sold_quantity' => 0,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'ticket_types_event_tenant_fk');

    // price_rules(event_id, tenant_id) -> events(id, tenant_id)
    assertForeignKeyViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenantA->id,
        'event_id' => $eventB->id,
        'type' => 'percentage_promo',
        'name' => 'Cross-Tenant Rule',
        'code' => 'HIJACK',
        'discount_percent' => 10,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_event_tenant_fk');

    // price_rules(ticket_type_id, event_id) -> ticket_types(id, event_id)
    assertForeignKeyViolationNamed(fn (): bool => DB::table('price_rules')->insert([
        'tenant_id' => $tenantA->id,
        'event_id' => $eventA->id,
        'ticket_type_id' => $ticketTypeB->id,
        'type' => 'early_bird',
        'name' => 'Cross-Event Ticket Type Rule',
        'override_price_minor' => 2000,
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]), 'price_rules_ticket_type_event_fk');
});
