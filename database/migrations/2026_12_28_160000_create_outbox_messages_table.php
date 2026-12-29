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
        Schema::create('outbox_messages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('message_id')->unique('outbox_messages_message_id_unique');
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('aggregate_type', 64);
            $table->bigInteger('aggregate_id');
            $table->string('event_type', 100);
            $table->integer('schema_version')->default(1);
            $table->string('routing_key', 100);
            $table->json('payload');
            $table->string('status', 32)->default('pending');
            $table->integer('attempts')->default(0);
            $table->string('leased_by', 64)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'leased_until', 'id'], 'outbox_messages_claim_idx');
            $table->index(['tenant_id', 'event_type', 'created_at'], 'outbox_messages_tenant_event_idx');
        });

        DB::statement("ALTER TABLE outbox_messages ADD CONSTRAINT outbox_messages_status_chk CHECK (status IN ('pending', 'published'))");
        DB::statement('ALTER TABLE outbox_messages ADD CONSTRAINT outbox_messages_attempts_non_negative_chk CHECK (attempts >= 0)');
        DB::statement('ALTER TABLE outbox_messages ADD CONSTRAINT outbox_messages_schema_version_positive_chk CHECK (schema_version >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_messages');
    }
};
