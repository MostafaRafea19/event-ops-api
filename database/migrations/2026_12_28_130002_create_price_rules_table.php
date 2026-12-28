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
        Schema::create('price_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('ticket_type_id')->nullable();
            $table->string('type', 32);
            $table->string('name', 150);
            $table->string('code', 64)->nullable();
            $table->bigInteger('override_price_minor')->nullable();
            $table->smallInteger('discount_percent')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'event_id', 'code']);
            $table->index(['event_id', 'is_active', 'type']);
            $table->foreign(['event_id', 'tenant_id'], 'price_rules_event_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('events')
                ->cascadeOnDelete();
            $table->foreign(['ticket_type_id', 'event_id'], 'price_rules_ticket_type_event_fk')
                ->references(['id', 'event_id'])
                ->on('ticket_types')
                ->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE price_rules ADD CONSTRAINT price_rules_override_price_non_negative_chk CHECK (override_price_minor IS NULL OR override_price_minor >= 0)');
        DB::statement('ALTER TABLE price_rules ADD CONSTRAINT price_rules_discount_percent_range_chk CHECK (discount_percent IS NULL OR (discount_percent >= 1 AND discount_percent <= 100))');
        DB::statement("ALTER TABLE price_rules ADD CONSTRAINT price_rules_early_bird_fields_chk CHECK (type <> 'early_bird' OR (ticket_type_id IS NOT NULL AND override_price_minor IS NOT NULL AND code IS NULL AND discount_percent IS NULL))");
        DB::statement("ALTER TABLE price_rules ADD CONSTRAINT price_rules_percentage_promo_fields_chk CHECK (type <> 'percentage_promo' OR (code IS NOT NULL AND discount_percent IS NOT NULL AND override_price_minor IS NULL))");
        DB::statement('ALTER TABLE price_rules ADD CONSTRAINT price_rules_ends_after_starts_chk CHECK (starts_at IS NULL OR ends_at IS NULL OR ends_at > starts_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('price_rules');
    }
};
