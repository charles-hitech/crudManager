<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Laravel Log" belongs with the other log pages (Audit Log, Sync History, Sync Records), not under Settings.
 * Takes the section name from the Audit Log menu (it can be renamed in Menu Manager) and goes to the end of that group.
 */
return new class extends Migration
{
    private const KEY = 'settings-log';

    public function up(): void
    {
        $section = DB::table('menu_items')->where('menu_key', 'logs')->value('section') ?: 'Activity Logs';
        if (! DB::table('menu_items')->where('menu_key', self::KEY)->exists()) {
            return;
        }

        $last = (int) DB::table('menu_items')->where('section', $section)->where('menu_key', '!=', self::KEY)->max('sort_order');

        DB::table('menu_items')->where('menu_key', self::KEY)->update([
            'section' => $section, 'sort_order' => $last + 10, 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('menu_items')->where('menu_key', self::KEY)->update(['section' => 'Settings', 'sort_order' => 153, 'updated_at' => now()]);
    }
};
