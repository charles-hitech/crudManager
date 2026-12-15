<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Generated from System Monitor > Database > Schema change by admin on 2026-12-09 20:03. Add column activity_log.remarks (varchar(255), nullable). */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (! $schema->hasTable('activity_log')) {
            return;
        }

        if (! $schema->hasColumn('activity_log', 'remarks')) {
            $schema->table('activity_log', function (Blueprint $table) {
                $table->string('remarks', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (! $schema->hasTable('activity_log')) {
            return;
        }

        if ($schema->hasColumn('activity_log', 'remarks')) {
            $schema->table('activity_log', function (Blueprint $table) {
                $table->dropColumn('remarks');
            });
        }
    }
};
