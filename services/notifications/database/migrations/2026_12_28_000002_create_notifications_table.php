<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('message_id')->unique('notifications_message_id_unique');
            $table->bigInteger('tenant_id');
            $table->bigInteger('order_id');
            $table->string('order_number', 64);
            $table->string('recipient_masked', 255);
            $table->char('currency', 3);
            $table->bigInteger('total_minor');
            $table->string('channel', 32)->default('log');
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->index(['tenant_id', 'order_id'], 'notifications_tenant_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
