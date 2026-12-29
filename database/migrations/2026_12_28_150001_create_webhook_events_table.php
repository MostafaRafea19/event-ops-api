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
        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32);
            $table->string('event_id', 128);
            $table->string('event_type', 64);
            $table->text('raw_body');
            $table->string('status', 24)->default('received');
            $table->integer('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id'], 'webhook_events_provider_event_uq');
            $table->index(['status', 'received_at']);
        });

        DB::statement("ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_status_valid_chk CHECK (status IN ('received', 'processed', 'failed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
