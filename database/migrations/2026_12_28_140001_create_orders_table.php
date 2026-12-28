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
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('event_id');
            $table->string('order_number', 32);
            $table->string('status', 24)->default('pending');
            $table->string('customer_email', 255);
            $table->string('promo_code', 64)->nullable();
            $table->char('currency', 3);
            $table->bigInteger('subtotal_minor');
            $table->bigInteger('discount_minor');
            $table->bigInteger('total_minor');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id', 'event_id']);
            $table->unique(['tenant_id', 'order_number']);
            $table->index(['status', 'expires_at']);
            $table->index(['tenant_id', 'created_at', 'id']);
            $table->index(['tenant_id', 'event_id', 'status']);

            $table->foreign(['event_id', 'tenant_id'], 'orders_event_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('events')
                ->restrictOnDelete();
        });

        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_valid_chk CHECK (status IN ('pending', 'paid', 'expired', 'cancelled', 'refund_required'))");
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_subtotal_non_negative_chk CHECK (subtotal_minor >= 0)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_discount_non_negative_chk CHECK (discount_minor >= 0)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_total_non_negative_chk CHECK (total_minor >= 0)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_total_matches_subtotal_minus_discount_chk CHECK (total_minor = subtotal_minor - discount_minor)');
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
