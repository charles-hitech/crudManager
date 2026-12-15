<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * app_settings (General / Email / Cron Jobs / Workflow state) becomes company-wise.
 * Existing rows move to the Default (lowest id) company, except the server-wide
 * version keys which stay global (company_id NULL).
 */
return new class extends Migration
{
    private const GLOBAL_KEYS = ['app_version', 'version_mode'];

    public function up(): void
    {
        if (! Schema::hasTable('app_settings') || Schema::hasColumn('app_settings', 'company_id')) {
            return;
        }

        Schema::table('app_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->after('id')->index();
            $table->foreign('company_id', 'fk_app_settings_company')->references('id')->on('companies')->cascadeOnDelete();
        });

        if ($default = DB::table('companies')->orderBy('id')->value('id')) {
            DB::table('app_settings')->whereNotIn('setting_key', self::GLOBAL_KEYS)->update(['company_id' => $default]);
        }

        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropUnique(['setting_key']);
            $table->unique(['company_id', 'setting_key'], 'uq_app_settings_company_key');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('app_settings', 'company_id')) {
            return;
        }
        // Keep one row per key (the lowest id) before restoring the single-column unique key.
        DB::statement('DELETE a FROM app_settings a JOIN app_settings b ON a.setting_key = b.setting_key AND a.id > b.id');

        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropUnique('uq_app_settings_company_key');
            $table->dropForeign('fk_app_settings_company');
            $table->dropColumn('company_id');
            $table->unique('setting_key');
        });
    }
};
