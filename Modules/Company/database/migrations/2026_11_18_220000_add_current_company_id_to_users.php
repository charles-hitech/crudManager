<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Remembers the company a user last switched to, so it survives logout/login. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'current_company_id')) {
            return;
        }

        Schema::table('users', function (Blueprint $t) {
            $t->unsignedBigInteger('current_company_id')->nullable();
            $t->foreign('current_company_id', 'fk_users_current_company')->references('id')->on('companies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropForeign('fk_users_current_company');
            $t->dropColumn('current_company_id');
        });
    }
};
