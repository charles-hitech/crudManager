<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Each company has its own theme accent colour (applied for everyone working in that company). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'accent')) {
            return;
        }

        Schema::table('companies', function (Blueprint $t) {
            $t->string('accent', 20)->default('emerald')->after('slug');
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('accent'));
    }
};
