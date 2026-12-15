<?php

namespace Modules\Settings\Services;

use Illuminate\Support\Facades\DB;
use Modules\MenuManagement\Models\MenuItem;
use Modules\MenuManagement\Services\MenuAccessService;
use Modules\MenuManagement\Support\MenuOrder;
use Modules\Settings\Models\CrudWidget;

/**
 * Keeps one Menu Management row per Data Studio screen (section "Data", key `data-<slug>`, is_custom = 1).
 * The row is what puts the screen in the sidebar and lets an admin see / reorder / delete it in Menu Management.
 * A new screen is assigned to every company, so it appears in Roles & Permissions; deleting the screen removes the
 * menu row, its company assignments and its role grants.
 */
class DataScreenMenu
{
    public const SECTION = 'Data';

    public static function keyFor(string $slug): string
    {
        return MenuAccessService::DATA_SCREEN_PREFIX.$slug;
    }

    public static function route(string $slug): string
    {
        return '/settings/data/'.$slug;
    }

    /**
     * Create or update the menu row of a widget (follows a changed slug) and remember its key on the widget.
     *
     * The icon / parent / position chosen in the builder (config.menu) are applied when the row is created and whenever
     * they differ from $previousMenu (what the screen had saved before); an unrelated save never overwrites what an
     * admin later changed in Menu Management.
     *
     * @param  array|null  $previousMenu  config.menu before this save (null = first sync / unknown: apply it)
     */
    public static function sync(CrudWidget $w, ?array $previousMenu = null): void
    {
        $menu = ($w->config['menu'] ?? []) + ['icon' => 'table', 'section' => self::SECTION, 'position' => 'last'];
        $applyMenu = $previousMenu === null || $previousMenu !== ($w->config['menu'] ?? null);

        DB::transaction(function () use ($w, $menu, $applyMenu) {
            $key = self::keyFor($w->slug);
            $old = $w->menu_key && $w->menu_key !== $key ? MenuItem::withTrashed()->where('menu_key', $w->menu_key)->first() : null;
            $item = $old ?? MenuItem::withTrashed()->where('menu_key', $key)->first();

            $attrs = [
                'menu_key' => $key,
                'label' => $w->title,
                'description' => 'Data screen for table '.$w->table_name,
                'route' => self::route($w->slug),
                'is_active' => (bool) $w->is_active,
                'is_custom' => true,
            ];
            if ($item) {
                if ($item->trashed()) {
                    $item->restore();
                }
                $item->update($attrs + ($applyMenu ? ['icon' => $menu['icon'], 'section' => $menu['section'], 'sort_order' => self::sortFor($menu['position'])] : []));
            } else {
                MenuItem::create($attrs + ['icon' => $menu['icon'], 'section' => $menu['section'], 'sort_order' => self::sortFor($menu['position'])]);
                // A new screen is offered to every company, so it shows in Roles & Permissions (an admin then grants it per role).
                self::assignToAllCompanies($key);
            }

            if ($w->menu_key !== $key) {
                $w->forceFill(['menu_key' => $key])->saveQuietly();
            }
        });

        MenuOrder::normalize();
    }

    /** `first` sorts before everything (MenuOrder::normalize renumbers right after), `last` after everything. */
    private static function sortFor(string $position): int
    {
        return $position === 'first' ? 0 : 999;
    }

    /** Give every company the menu (company_menus). Safe to repeat. */
    public static function assignToAllCompanies(string $menuKey): void
    {
        $rows = DB::table('companies')->pluck('id')->map(fn ($id) => ['company_id' => $id, 'menu_key' => $menuKey])->all();
        if ($rows) {
            DB::table('company_menus')->insertOrIgnore($rows);
        }
    }

    /**
     * Remove the menu row for good together with every role grant and company assignment of it.
     * Only custom rows are ever removed. The FKs cascade too, but the rows are deleted explicitly so cleanup
     * never depends on them.
     */
    public static function remove(?string $menuKey): void
    {
        if (! $menuKey || ! str_starts_with($menuKey, MenuAccessService::DATA_SCREEN_PREFIX)) {
            return;
        }
        DB::transaction(function () use ($menuKey) {
            DB::table('menu_role_permissions')->where('menu_key', $menuKey)->delete();
            DB::table('company_menus')->where('menu_key', $menuKey)->delete();
            MenuItem::withTrashed()->where('menu_key', $menuKey)->where('is_custom', true)->forceDelete();
        });
        MenuOrder::normalize();
    }
}
