<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Push device kept after its user signed out ("Keep alerts on this device after sign out").
 * While set, the device only gets a generic alert (no details) that opens the sign-in page.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('push_devices') && ! Schema::hasColumn('push_devices', 'signed_out_at')) {
            Schema::table('push_devices', function (Blueprint $table) {
                $table->timestamp('signed_out_at')->nullable()->after('last_used_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('push_devices', 'signed_out_at')) {
            Schema::table('push_devices', function (Blueprint $table) {
                $table->dropColumn('signed_out_at');
            });
        }
    }
};
