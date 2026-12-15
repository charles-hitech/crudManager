<?php

namespace Modules\MenuManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Modules\MenuManagement\Models\MenuItem;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Menu Manager: controls how each sidebar item looks and where it points
 * (icon, route, active flag, sort order). Who may access an item is managed
 * per role on the Roles page, not here.
 */
class MenuManagementController extends Controller
{
    /** Items that must stay active so an admin can never lock themselves out. */
    private const ALWAYS_ACTIVE = ['menu-manager', 'roles', 'users'];

    public function index()
    {
        $sections = [];
        foreach (MenuItem::orderBy('sort_order')->orderBy('section')->get() as $item) {
            $sections[$item->section][] = [
                'menu_key' => $item->menu_key,
                'label' => $item->label,
                'section' => $item->section,
                'description' => $item->description,
                'icon' => $item->icon,
                'route' => $item->route,
                'requires_setting' => $item->requires_setting,
                'is_active' => (bool) $item->is_active,
                'sort_order' => (int) $item->sort_order,
                'locked_active' => in_array($item->menu_key, self::ALWAYS_ACTIVE, true),
                'is_custom' => (bool) $item->is_custom,
                'impact' => $item->is_custom ? $this->impact($item->menu_key) : null,
            ];
        }

        return Inertia::render('MenuManagement::Index', [
            'pageTitle' => 'Menu Management',
            'sections' => collect($sections)->map(fn ($items, $name) => ['name' => (string) $name, 'items' => $items])->values(),
            'sectionNames' => collect($sections)->keys()->map(fn ($n) => (string) $n)->values(),
        ]);
    }

    public function save(Request $request)
    {
        $submitted = $request->input('items', []);

        if (empty($submitted) || ! is_array($submitted)) {
            return redirect('/menu-manager')->with('flash_message', 'No data submitted.')->with('flash_type', 'warning');
        }

        /** @var Collection<string, MenuItem> $existing */
        $existing = MenuItem::all()->keyBy('menu_key');

        // Normalise routes first so validation sees what will actually be stored.
        $items = [];
        foreach ($submitted as $key => $data) {
            if (! isset($existing[$key]) || ! is_array($data)) {
                continue;
            }
            $route = '/'.trim(trim((string) ($data['route'] ?? '')), '/');
            $items[$key] = [
                'label' => trim((string) ($data['label'] ?? '')),
                'description' => trim((string) ($data['description'] ?? '')),
                'section' => trim((string) ($data['section'] ?? '')),
                'icon' => strtolower(trim((string) ($data['icon'] ?? ''))),
                'route' => $route,
                'is_active' => in_array($key, self::ALWAYS_ACTIVE, true) ? true : ! empty($data['is_active']),
                'sort_order' => $data['sort_order'] ?? 0,
            ];
        }

        $validator = Validator::make(['items' => $items], [
            'items.*.label' => ['required', 'string', 'max:100'],
            'items.*.description' => ['nullable', 'string', 'max:200'],
            'items.*.section' => ['required', 'string', 'max:100'],
            'items.*.icon' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9-]+$/'],
            'items.*.route' => ['required', 'string', 'max:200', 'regex:/^\/[A-Za-z0-9\-_\/\.]*$/'],
            'items.*.sort_order' => ['required', 'integer', 'min:0', 'max:999'],
        ], [
            'items.*.icon.regex' => 'Use a Bootstrap icon name, e.g. gear or box-seam.',
            'items.*.route.regex' => 'Route must be a path like /orders (letters, numbers, - _ / . only).',
        ]);

        $validator->after(function ($v) use ($items, $existing) {
            // Routes must be unique across ALL menu items (submitted values win over stored ones).
            $owners = [];
            foreach ($existing as $key => $item) {
                $owners[$key] = $items[$key]['route'] ?? $item->route;
            }
            $counts = array_count_values($owners);

            foreach ($items as $key => $data) {
                if (($counts[$owners[$key]] ?? 0) > 1) {
                    $v->errors()->add("items.$key.route", 'This route is already used by another menu item.');
                } elseif ($data['route'] !== $existing[$key]->route && ! $this->routeExists($data['route'])) {
                    $v->errors()->add("items.$key.route", 'No page exists at this route.');
                }
            }
        });

        if ($validator->fails()) {
            return back()->withErrors($validator)->with('flash_message', 'Please fix the highlighted menu items.')->with('flash_type', 'danger');
        }

        DB::transaction(function () use ($items) {
            foreach ($items as $key => $data) {
                MenuItem::where('menu_key', $key)->update([
                    'label' => $data['label'],
                    'description' => $data['description'] !== '' ? $data['description'] : null,
                    'section' => $data['section'],
                    'icon' => $data['icon'],
                    'route' => $data['route'],
                    'is_active' => $data['is_active'],
                    'sort_order' => (int) $data['sort_order'],
                ]);
            }
        });

        return redirect('/menu-manager')->with('flash_message', 'Menu updated — '.count($items).' item(s) saved.')->with('flash_type', 'success');
    }

    /** What deleting a custom item takes with it: a Data Studio screen names its table and row count. */
    private function impact(string $menuKey): ?array
    {
        if (! class_exists(\Modules\Settings\Models\CrudWidget::class)) {
            return null;
        }
        $w = \Modules\Settings\Models\CrudWidget::where('menu_key', $menuKey)->first();
        if (! $w) {
            return null;
        }
        $rows = \Modules\Settings\Services\SchemaInspector::tableRows(true);

        return ['table' => $w->table_name, 'rows' => $rows[$w->table_name] ?? 0];
    }

    /**
     * Delete a custom menu item (one a feature created, e.g. a Data Studio screen). Built-in items are never deleted:
     * the seeder and module migrations would bring them back. A hard delete, so the FKs also clear its role / company grants.
     */
    public function destroy(Request $request, string $key)
    {
        $item = MenuItem::where('menu_key', $key)->firstOrFail();
        abort_unless($item->is_custom, 403, 'Only custom menu items can be deleted.');

        DB::transaction(function () use ($item) {
            // A Data Studio screen goes together with its menu item.
            if (class_exists(\Modules\Settings\Models\CrudWidget::class)) {
                \Modules\Settings\Models\CrudWidget::where('menu_key', $item->menu_key)->delete();
            }
            // Role grants and company assignments go with it (explicit, so it never depends on the FK cascade).
            DB::table('menu_role_permissions')->where('menu_key', $item->menu_key)->delete();
            DB::table('company_menus')->where('menu_key', $item->menu_key)->delete();
            $item->forceDelete();
        });
        \Modules\MenuManagement\Support\MenuOrder::normalize();

        app(\Modules\Core\Services\ActivityLogger::class)->log('warning', "Custom menu item deleted: {$item->label} ({$item->menu_key})", 'menu', ['event' => 'menu_deleted', 'user' => $request->user()?->username, 'ip' => $request->ip()], $request->user()?->id !== null ? (string) $request->user()->id : null);

        return redirect('/menu-manager')->with('flash_message', "\"{$item->label}\" deleted.")->with('flash_type', 'success');
    }

    /** True when a GET request to $path would reach a registered application route. */
    private function routeExists(string $path): bool
    {
        try {
            app('router')->getRoutes()->match(Request::create($path, 'GET'));

            return true;
        } catch (HttpExceptionInterface) {
            return false;
        }
    }
}
