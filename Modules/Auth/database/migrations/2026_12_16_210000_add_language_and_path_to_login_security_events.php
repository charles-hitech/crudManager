<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Login Security details: the browser language and the page that was requested. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('login_security_events') && ! Schema::hasColumn('login_security_events', 'language')) {
            Schema::table('login_security_events', function (Blueprint $t) {
                $t->string('language', 60)->nullable()->after('device');
                $t->string('path', 120)->nullable()->after('language');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('login_security_events', 'language')) {
            Schema::table('login_security_events', fn (Blueprint $t) => $t->dropColumn(['language', 'path']));
        }
    }
};
