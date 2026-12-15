<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // enum('erply_pull') -> plain string so shopify_push (and future directions) can be stored.
        DB::statement("ALTER TABLE sync_log MODIFY direction VARCHAR(30) NOT NULL DEFAULT 'erply_pull'");

        Schema::table('sync_log', function (Blueprint $table) {
            $table->index(['mode', 'entity_type', 'status'], 'idx_mode_entity_status');
        });
    }

    public function down(): void
    {
        Schema::table('sync_log', function (Blueprint $table) {
            $table->dropIndex('idx_mode_entity_status');
        });
        DB::statement("DELETE FROM sync_log WHERE direction <> 'erply_pull'");
        DB::statement("ALTER TABLE sync_log MODIFY direction ENUM('erply_pull') NOT NULL");
    }
};
