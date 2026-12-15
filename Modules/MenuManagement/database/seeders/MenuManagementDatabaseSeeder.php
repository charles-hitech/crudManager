<?php

namespace Modules\MenuManagement\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\MenuManagement\Support\MenuOrder;

/**
 * Replicates the cumulative menu_items/menu_role_permissions seed across
 * migrations 010, 013, 014: 18 sidebar items across 4 sections, with the
 * final per-role permission set after 014's admin grant for mode-switch
 * (user: 11 items; admin: 16 + mode-switch = 17; superadmin: all 18).
 * "Menu Manager" itself is intentionally NOT a row here — its sidebar
 * link is hardcoded superadmin-only, exactly like the legacy app.
 */
class MenuManagementDatabaseSeeder extends Seeder
{
    private const ITEMS = [
        ['dashboard', 'Dashboard', 'speedometer2', '/', 'Dashboard', 10, null],
        ['logs', 'Audit Log', 'journal-text', '/logs', 'Logs', 110, null],
        ['settings', 'Integration Setting', 'gear', '/settings', 'Setting', 150, null],
        ['roles', 'Roles', 'shield-lock', '/roles', 'Admin', 160, null],
        ['users', 'Users', 'people', '/users', 'Admin', 170, null],
        ['mode-switch', 'Mode Management', 'toggles', '/mode', 'Admin', 180, null],
        ['menu-manager', 'Menu Management', 'layout-sidebar', '/menu-manager', 'Admin', 190, null],
    ];

    /** Super-admin-only menus: never assignable to a company (see CompanyController::SUPER_ONLY). */
    private const NOT_FOR_COMPANIES = ['companies', 'system-monitor', 'security', 'database-manage'];

    private const DESCRIPTIONS = [
        'dashboard' => 'Overview of sync health and recent activity',
        'logs' => 'Complete audit trail of system actions',
        'settings' => 'API credentials and sync options',
        'roles' => 'Roles and what each can access',
        'users' => 'User accounts and their roles',
        'mode-switch' => 'Switch between Demo and Live mode',
        'menu-manager' => 'Rename, reorder and regroup menus',
    ];

    private const USER_KEYS = ['dashboard', 'logs'];

    private const ADMIN_EXTRA_KEYS = ['settings'];

    public function run(): void
    {
        foreach (self::ITEMS as [$key, $label, $icon, $route, $section, $sort, $requires]) {
            DB::table('menu_items')->updateOrInsert(
                ['menu_key' => $key],
                [
                    'label' => $label,
                    'icon' => $icon,
                    'route' => $route,
                    'section' => $section,
                    'sort_order' => $sort,
                    'is_active' => true,
                    'requires_setting' => $requires,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        // Fill descriptions only where none is set, so admin edits survive a re-seed.
        foreach (self::DESCRIPTIONS as $key => $text) {
            DB::table('menu_items')->where('menu_key', $key)->whereNull('description')->update(['description' => $text]);
        }

        $adminKeys = array_merge(self::USER_KEYS, self::ADMIN_EXTRA_KEYS, ['users', 'mode-switch']);
        $superadminKeys = array_merge(self::USER_KEYS, self::ADMIN_EXTRA_KEYS, ['users', 'roles', 'mode-switch', 'menu-manager']);

        $grants = [
            'user' => self::USER_KEYS,
            'admin' => $adminKeys,
            'superadmin' => $superadminKeys,
        ];

        foreach ($grants as $role => $keys) {
            foreach ($keys as $key) {
                DB::table('menu_role_permissions')->updateOrInsert(
                    ['menu_key' => $key, 'role' => $role],
                    ['access_level' => 'write']
                );
            }
        }

        // Parent menus in fixed order: Dashboard, Logs, Setting, Admin.
        MenuOrder::normalize();

        $this->giveDefaultCompanyAllMenus();
    }

    /**
     * The Default company gets every assignable menu (company_menus), so a fresh database shows the whole
     * sidebar for it. Safe to re-run; other companies are not touched (their menus are set in Companies).
     */
    private function giveDefaultCompanyAllMenus(): void
    {
        if (! Schema::hasTable('companies') || ! Schema::hasTable('company_menus')) {
            return;
        }

        $companyId = DB::table('companies')->where('slug', 'default')->value('id');
        if (! $companyId) {
            return;
        }

        $keys = DB::table('menu_items')->whereNull('deleted_at')->whereNotIn('menu_key', self::NOT_FOR_COMPANIES)->pluck('menu_key');
        foreach ($keys as $key) {
            DB::table('company_menus')->updateOrInsert(['company_id' => $companyId, 'menu_key' => $key], []);
        }
    }
}
