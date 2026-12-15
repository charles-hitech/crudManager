<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the company's own database was created and its schema loaded (db_ready only says it is in use). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'db_created_at')) {
            return;
        }

        Schema::table('companies', function (Blueprint $t) {
            $t->timestamp('db_created_at')->nullable()->after('db_ready');
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('db_created_at'));
    }
};
