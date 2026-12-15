<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Optional auto-up time for a company that is down: once it passes, the company is up again by itself. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'down_until')) {
            return;
        }

        Schema::table('companies', function (Blueprint $t) {
            $t->timestamp('down_until')->nullable()->after('down_at');
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('down_until'));
    }
};
