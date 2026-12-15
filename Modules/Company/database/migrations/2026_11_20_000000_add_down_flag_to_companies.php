<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-company "down" (maintenance) switch, separate from is_active (which signs users out).
 * While down: the company's cron/sync jobs stop, DB writes are blocked and its users see a maintenance page.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'is_down')) {
            return;
        }

        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('is_down')->default(false)->after('is_active');
            $t->timestamp('down_at')->nullable()->after('is_down');
            $t->string('down_message', 500)->nullable()->after('down_at');
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['is_down', 'down_at', 'down_message']));
    }
};
