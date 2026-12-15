<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which companies multi-tenancy applies to. A company can only get its own database when the master switch
 * (Settings > General) is on AND this flag is set. Companies already on their own database stay allowed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'tenancy_enabled')) {
            return;
        }

        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('tenancy_enabled')->default(false)->after('db_ready');
        });

        DB::table('companies')->where('db_ready', 1)->update(['tenancy_enabled' => 1]);
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('tenancy_enabled'));
    }
};
