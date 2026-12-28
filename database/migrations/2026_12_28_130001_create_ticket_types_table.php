<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_types', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('event_id');
            $table->string('name', 150);
            $table->bigInteger('base_price_minor');
            $table->integer('capacity');
            $table->integer('held_quantity')->default(0);
            $table->integer('sold_quantity')->default(0);
            $table->timestamp('sales_starts_at')->nullable();
            $table->timestamp('sales_ends_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'event_id']);
            $table->index(['tenant_id', 'event_id']);
            $table->foreign(['event_id', 'tenant_id'], 'ticket_types_event_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('events')
                ->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE ticket_types ADD CONSTRAINT ticket_types_base_price_non_negative_chk CHECK (base_price_minor >= 0)');
        DB::statement('ALTER TABLE ticket_types ADD CONSTRAINT ticket_types_capacity_non_negative_chk CHECK (capacity >= 0)');
        DB::statement('ALTER TABLE ticket_types ADD CONSTRAINT ticket_types_held_non_negative_chk CHECK (held_quantity >= 0)');
        DB::statement('ALTER TABLE ticket_types ADD CONSTRAINT ticket_types_sold_non_negative_chk CHECK (sold_quantity >= 0)');
        DB::statement('ALTER TABLE ticket_types ADD CONSTRAINT ticket_types_inventory_bounds_chk CHECK (held_quantity + sold_quantity <= capacity)');
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_types');
    }
};
