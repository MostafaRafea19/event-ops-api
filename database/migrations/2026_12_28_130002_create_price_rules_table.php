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
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('ticket_type_id')->nullable()->constrained('ticket_types')->cascadeOnDelete();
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
        });

        DB::statement('ALTER TABLE price_rules ADD CONSTRAINT price_rules_override_price_non_negative_chk CHECK (override_price_minor IS NULL OR override_price_minor >= 0)');
        DB::statement('ALTER TABLE price_rules ADD CONSTRAINT price_rules_discount_percent_range_chk CHECK (discount_percent IS NULL OR (discount_percent >= 1 AND discount_percent <= 100))');
    }

    public function down(): void
    {
        Schema::dropIfExists('price_rules');
    }
};
