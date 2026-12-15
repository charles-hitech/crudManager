<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When this company's rows were copied from the shared database into its own database and verified. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'db_data_moved_at')) {
            return;
        }

        Schema::table('companies', function (Blueprint $t) {
            $t->timestamp('db_data_moved_at')->nullable()->after('db_created_at');
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('db_data_moved_at'));
    }
};
