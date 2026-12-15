<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\MenuManagement\Support\MenuOrder;

/**
 * Analytics Report becomes its own parent menu, System Monitor goes back under Setting, and Voice is the
 * footer agent (it stays a menu row only so Menu Management controls who sees it; it is not listed in the nav).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('menu_items')->where('menu_key', 'analytics')->update(['section' => 'Analytics']);
        DB::table('menu_items')->where('menu_key', 'system-monitor')->update(['section' => 'Setting', 'sort_order' => 154]);
        DB::table('menu_items')->where('menu_key', 'voice')->update([
            'description' => 'Footer voice and text agent (English). Turn it on or off here; it is not shown as a menu link.',
        ]);

        MenuOrder::normalize();
    }

    public function down(): void
    {
        DB::table('menu_items')->whereIn('menu_key', ['analytics', 'system-monitor'])->update(['section' => 'Dashboard']);
        MenuOrder::normalize();
    }
};
