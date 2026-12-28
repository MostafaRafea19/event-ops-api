<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE ticket_types ADD CONSTRAINT ticket_types_sales_ends_after_starts_chk CHECK (sales_starts_at IS NULL OR sales_ends_at IS NULL OR sales_ends_at > sales_starts_at)');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE ticket_types DROP CONSTRAINT ticket_types_sales_ends_after_starts_chk');
        } else {
            DB::statement('ALTER TABLE ticket_types DROP CHECK ticket_types_sales_ends_after_starts_chk');
        }
    }
};
