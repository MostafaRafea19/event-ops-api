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
        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('ticket_type_id');
            $table->string('ticket_type_name', 150);
            $table->char('currency', 3);
            $table->integer('quantity');
            $table->bigInteger('base_unit_price_minor');
            $table->bigInteger('effective_unit_price_minor');
            $table->bigInteger('line_subtotal_minor');
            $table->bigInteger('line_discount_minor');
            $table->bigInteger('line_total_minor');
            $table->json('pricing_snapshot');
            $table->timestamps();

            $table->unique(['order_id', 'ticket_type_id']);
            $table->index(['tenant_id', 'ticket_type_id']);

            $table->foreign(['order_id', 'tenant_id', 'event_id'], 'order_items_order_tenant_event_fk')
                ->references(['id', 'tenant_id', 'event_id'])
                ->on('orders')
                ->restrictOnDelete();
            $table->foreign(['ticket_type_id', 'event_id'], 'order_items_ticket_type_event_fk')
                ->references(['id', 'event_id'])
                ->on('ticket_types')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_quantity_positive_chk CHECK (quantity > 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_base_unit_price_non_negative_chk CHECK (base_unit_price_minor >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_effective_unit_price_non_negative_chk CHECK (effective_unit_price_minor >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_line_subtotal_non_negative_chk CHECK (line_subtotal_minor >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_line_discount_non_negative_chk CHECK (line_discount_minor >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_line_total_non_negative_chk CHECK (line_total_minor >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_line_total_matches_chk CHECK (line_total_minor = line_subtotal_minor - line_discount_minor)');
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
