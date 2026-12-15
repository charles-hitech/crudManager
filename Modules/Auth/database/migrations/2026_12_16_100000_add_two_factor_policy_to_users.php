<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Per-user two-factor policy: default (follow the company rule) | exempt (never forced) | off (2FA not available). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'two_factor_policy')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('two_factor_policy', 10)->default('default');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'two_factor_policy')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('two_factor_policy');
            });
        }
    }
};
