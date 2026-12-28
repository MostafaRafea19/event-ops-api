<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->string('token_type', 16)->nullable()->after('id');
            $table->foreignId('tenant_id')->nullable()->after('token_type')->constrained('tenants')->cascadeOnDelete();
            $table->integer('rate_limit_per_minute')->nullable()->after('abilities');
            $table->index(['token_type', 'tenant_id']);
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropIndex(['token_type', 'tenant_id']);
            $table->dropConstrainedForeignId('tenant_id');
            $table->dropColumn(['token_type', 'rate_limit_per_minute']);
        });
    }
};
