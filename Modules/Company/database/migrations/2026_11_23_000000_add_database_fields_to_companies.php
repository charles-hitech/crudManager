<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Database-per-company foundation: where each company's own database lives.
 * db_ready stays false (and nothing changes) until that database has been created and migrated.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'db_name')) {
            return;
        }

        Schema::table('companies', function (Blueprint $t) {
            $t->string('db_name', 64)->nullable()->after('slug');
            $t->string('db_host', 255)->nullable()->after('db_name');
            $t->string('db_username', 128)->nullable()->after('db_host');
            $t->text('db_password')->nullable()->after('db_username');
            $t->boolean('db_ready')->default(false)->after('db_password');
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['db_name', 'db_host', 'db_username', 'db_password', 'db_ready']));
    }
};
