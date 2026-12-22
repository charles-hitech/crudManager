<?php

namespace Modules\MenuManagement\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Company\Services\CurrentCompany;

/**
 * Replicates Auth::loadAccessCache()/canRead()/canWrite(): superadmin
 * always passes (no DB lookup, mirroring the legacy ['*' => 'write']
 * short-circuit); every other role's menu_key => access_level map is
 * loaded once and cached for the lifetime of this service instance
 * (bound as a singleton, matching the legacy's per-request static cache).
 */
class MenuAccessService
{
    /** Menus only a super admin or a developer may open (Cron Jobs tab, Laravel Log), whatever the role permissions say. */
    public const PLATFORM_ONLY = ['settings-cron', 'settings-log'];

    /** Menus only a super admin may open (System Monitor, Menu Management). */
    public const SUPER_ONLY = ['system-monitor', 'security', 'database-manage', 'menu-manager', 'settings-data-studio', 'settings-socket', 'settings-push', 'settings-ai', 'settings-batch', 'settings-conditions', 'login-security'];

    /** Menus created from Data Studio (one per data screen) carry this key prefix. They follow the normal role permissions. */
    public const DATA_SCREEN_PREFIX = 'data-';

    /** True for a menu only a super admin may open (the builder itself, System Monitor, Menu Management). */
    public static function isSuperOnly(string $menuKey): bool
    {
        return in_array($menuKey, self::SUPER_ONLY, true);
    }

    /** Menus for super admins and company admins (role "admin") only: Mode Management (its Reset Demo Data is super admin only). */
    public const ADMIN_OR_SUPER = ['mode-switch'];

    private array $cache = [];

    public function canWrite(?User $user, string $menuKey): bool
    {
        if (! $user) {
            return false;
        }

        if (! $this->passesRoleGate($user, $menuKey)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return $this->companyHas($user, $menuKey) && ($this->load($user->role)[$menuKey] ?? null) === 'write';
    }

    public function canRead(?User $user, string $menuKey): bool
    {
        if (! $user) {
            return false;
        }

        if (! $this->passesRoleGate($user, $menuKey)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return $this->companyHas($user, $menuKey) && isset($this->load($user->role)[$menuKey]);
    }

    /** Fixed role rules that apply whatever the stored role permissions say. */
    private function passesRoleGate(User $user, string $menuKey): bool
    {
        if (self::isSuperOnly($menuKey) && ! $user->isSuperAdmin()) {
            return false;
        }

        if (in_array($menuKey, self::ADMIN_OR_SUPER, true) && ! $user->isSuperAdmin() && $user->role !== User::ROLE_ADMIN) {
            return false;
        }

        return ! (in_array($menuKey, self::PLATFORM_ONLY, true) && ! $user->canUsePlatformMenus());
    }

    /** Non-super users only reach menus assigned to their current company. */
    private function companyHas(User $user, string $menuKey): bool
    {
        return in_array($menuKey, app(CurrentCompany::class)->menuKeys($user), true);
    }

    private function load(string $role): array
    {
        if (! isset($this->cache[$role])) {
            $this->cache[$role] = DB::table('menu_role_permissions')
                ->where('role', $role)
                ->pluck('access_level', 'menu_key')
                ->all();
        }

        return $this->cache[$role];
    }
}
