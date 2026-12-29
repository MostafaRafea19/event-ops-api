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
        Schema::table('orders', function (Blueprint $table): void {
            $table->unique(['id', 'tenant_id']);
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('order_id');
            $table->string('provider', 32);
            $table->string('provider_payment_id', 128)->nullable();
            $table->string('status', 24)->default('pending');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('checkout_url', 512)->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_payment_id'], 'payments_provider_ref_uq');
            $table->index(['tenant_id', 'order_id']);

            $table->foreign(['order_id', 'tenant_id'], 'payments_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('orders')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_positive_chk CHECK (amount_minor > 0)');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_status_valid_chk CHECK (status IN ('pending', 'succeeded', 'failed', 'refund_required', 'review_required'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['id', 'tenant_id']);
        });
    }
};
