<?php

namespace App\View\Composers;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Services\ModeManager;
use Modules\Core\Support\CompanyDB;
use Modules\MenuManagement\Services\MenuAccessService;

/**
 * Replicates the dynamic sidebar-building block in the legacy
 * templates/layout.php: one JOIN query for visible menu items per role,
 * one query for the active mode's settings (for requires_setting gating),
 * grouped by section in sort_order, with the three different
 * requires_setting default-fallback rules preserved verbatim, the
 * and the hardcoded
 * superadmin-only "Menu Manager" link appended to the Administration
 * section (which is NOT a menu_items row in the legacy app either).
 */
class SidebarComposer
{
    public function compose(View $view): void
    {
        [$sections, $mode] = $this->build();

        $view->with(['navSections' => $sections, 'activeMode' => $mode]);
    }

    /** Menus a super admin always sees: they are never assignable to a company (CompanyController::SUPER_ONLY). */
    private const ALWAYS_FOR_SUPER = ['companies', 'system-monitor', 'security', 'database-manage', 'settings-data-studio', 'settings-socket', 'settings-push', 'settings-ai', 'login-security'];

    /**
     * Visible menu sections (keyed by section name) plus the active mode.
     * Shared by the Blade layout composer and the Inertia shared props.
     *
     * @return array{0: array<string, list<object>>, 1: string}
     */
    public function build(): array
    {
        $user = auth()->user();
        $role = $user?->role ?? 'user';
        $mode = app(ModeManager::class)->getActiveMode();

        $query = DB::table('menu_items as mi')->where('mi.is_active', 1)->orderBy('mi.sort_order');

        if ($user?->isSuperAdmin()) {
            // Super roles keep full access, but the menu only lists what is assigned to the current company
            // (Companies → menus), like everyone else. "Companies" can never be assigned to a company, so it is always listed.
            // No current company at all (nothing assigned yet): list everything so nobody is locked out.
            $companies = app(CurrentCompany::class);
            if ($companies->current($user) !== null) {
                $query->where(fn ($q) => $q->whereIn('mi.menu_key', $companies->menuKeys($user))->orWhereIn('mi.menu_key', self::ALWAYS_FOR_SUPER));
            }
            $items = $query->select('mi.menu_key', 'mi.label', 'mi.description', 'mi.icon', 'mi.route', 'mi.section', 'mi.sort_order', 'mi.requires_setting')->get();
        } else {
            $items = $query
                ->join('menu_role_permissions as mrp', 'mrp.menu_key', '=', 'mi.menu_key')
                ->where('mrp.role', $role)
                ->whereIn('mi.menu_key', app(CurrentCompany::class)->menuKeys($user))
                ->select('mi.menu_key', 'mi.label', 'mi.description', 'mi.icon', 'mi.route', 'mi.section', 'mi.sort_order', 'mi.requires_setting', 'mrp.access_level')
                ->get();

            // Cron Jobs and Laravel Log are for super admins and developers only; Mode Management for super admins only
            // (this branch is never reached by a super admin).
            $hidden = MenuAccessService::SUPER_ONLY;
            if ($user?->role !== User::ROLE_ADMIN) {
                $hidden = array_merge($hidden, MenuAccessService::ADMIN_OR_SUPER);
            }
            if (! $user?->canUsePlatformMenus()) {
                $hidden = array_merge($hidden, MenuAccessService::PLATFORM_ONLY);
            }
            $items = $items->reject(fn ($i) => in_array($i->menu_key, $hidden, true) || MenuAccessService::isSuperOnly($i->menu_key))->values();
        }

        $settings = CompanyDB::table('settings')
            ->where('mode', $mode)
            ->pluck('setting_value', 'setting_key');

        $sections = [];

        foreach ($items as $item) {
            if (! empty($item->requires_setting)) {
                $req = $item->requires_setting;
                if (($settings[$req] ?? '0') !== '1') {
                    continue;
                }
            }

            $sections[$item->section][] = $item;
        }

        return [$sections, $mode];
    }
}
