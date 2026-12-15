<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Analytics Report and the SyncCare Agent always filter sync_log by company, mode and a time window. One composite
 * index serves that, so 7 / 30 day reports stay fast when the table holds millions of rows.
 */
return new class extends Migration
{
    private const INDEX = 'idx_sync_log_company_mode_synced';

    public function up(): void
    {
        if (! Schema::hasTable('sync_log') || ! Schema::hasColumn('sync_log', 'company_id') || Schema::hasIndex('sync_log', self::INDEX)) {
            return;
        }

        Schema::table('sync_log', function (Blueprint $table) {
            $table->index(['company_id', 'mode', 'synced_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('sync_log') && Schema::hasIndex('sync_log', self::INDEX)) {
            Schema::table('sync_log', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
