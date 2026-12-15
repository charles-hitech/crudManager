<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Modules\Core\Services\ActivityLogger;
use Modules\Core\Support\CompanyDB;
use Modules\Core\Tenancy\TenantManager;
use Modules\MenuManagement\Models\MenuItem;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Models\CrudWidget;
use Modules\Settings\Services\CrudConditionEvaluator;
use Modules\Settings\Services\CrudRuntime;
use Modules\Settings\Services\CrudSchemaMapper;
use Modules\Settings\Services\DataStudioSyncGate;
use Modules\Settings\Services\DataScreenMenu;
use Modules\Settings\Services\SchemaAudit;
use Modules\Settings\Services\SchemaChangeException;
use Modules\Settings\Services\SchemaInspector;

/**
 * Settings -> CRUD Builder: pick an existing table, shape its CRUD screen (field types, status, conditions, sync)
 * and save it as a widget. System super admin only; only tables on SchemaInspector::allowedTables().
 */
class CrudBuilderController extends Controller
{
    private const BLOCKED = CrudSchemaMapper::BLOCKED_TABLES;

    private function guard(Request $request): void
    {
        abort_unless($request->user()?->canManageMaintenance(), 403, 'Only a system super admin can use Data Studio.');
    }

    public function index(Request $request)
    {
        $this->guard($request);

        return Inertia::render('Settings::DataStudio/Index', [
            'pageTitle' => 'Data Studio',
            'widgets' => $this->widgetList(),
            'tables' => $this->tables(),
            'menuSections' => $this->menuSections(),
            'meta' => [
                'fieldTypes' => CrudSchemaMapper::FIELD_TYPES, 'ops' => CrudSchemaMapper::OPS, 'scopes' => CrudSchemaMapper::SCOPES,
                'colors' => ['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'dark'],
            ],
            'canWrite' => Gate::allows('menu-write', 'settings-data-studio'),
            // "Create table" from the table picker (the same Schema change flow as System Monitor > Migrations & schema)
            'canSchema' => (bool) $request->user()?->canManageMaintenance(),
            'githubBranches' => array_values((array) config('ui_columns.github.branches', [])),
        ]);
    }

    /** GET ?table=&widget= : the default config of a table (merged under the saved one when editing). */
    public function columns(Request $request)
    {
        $this->guard($request);
        $table = (string) $request->query('table', '');
        abort_if(in_array($table, self::BLOCKED, true), 422, 'This table cannot have a data screen.');
        try {
            $schema = SchemaInspector::table($table, true);
        } catch (SchemaChangeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $readOnly = ! in_array($table, SchemaInspector::allowedTables(), true);
        $config = CrudSchemaMapper::defaultConfig($table, $schema['columns'], $schema['indexes'], CrudSchemaMapper::guessRefs($table, $schema));
        $gate = DataStudioSyncGate::for($table, $schema['columns']);
        $widget = $request->filled('widget') ? CrudWidget::find($request->integer('widget')) : null;
        $pk = CrudSchemaMapper::primaryKey($schema['indexes'], $schema['columns']);
        if ($widget && $widget->table_name === $table) {
            $config = $this->merge($config, (array) $widget->config);
        }

        return response()->json([
            'config' => $readOnly ? $this->lockReadOnly($config) : $config, 'primary_key' => $pk, 'indexed' => collect($schema['indexes'])->map(fn ($i) => $i['columns'][0] ?? null)->filter()->unique()->values()->all(), 'table_rows' => (int) $schema['rows'], 'sync_gate' => $gate, 'read_only' => $readOnly,
            'encrypted' => \App\Support\ColumnCrypt::registry()[$table] ?? [],
            'encryptable' => collect(array_keys($schema['columns']))->mapWithKeys(fn ($n) => [$n => $readOnly ? 'System table: view only.' : CrudSchemaMapper::encryptReason($table, $n, $schema)])->all(),
            'protection_on' => AppSetting::dataProtectionEnabled(),
            'widget' => $widget ? ['id' => $widget->id, 'slug' => $widget->slug, 'title' => $widget->title, 'is_active' => $widget->is_active, 'per_page' => $widget->per_page] : null,
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * POST {table, column, on}: store one column of a saved screen's table encrypted (or plain again). Converts the stored rows right
     * now through Data Protection (master PIN; a very big table is refused with the command to run instead).
     */
    public function encrypt(Request $request)
    {
        $this->guard($request);
        $d = $request->validate(['table' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_]+$/'], 'column' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_]+$/'], 'on' => ['required', 'boolean']]);
        abort_unless(config('app.key'), 422, 'APP_KEY is not set: encrypted data could never be read again.');
        abort_unless(AppSetting::dataProtectionEnabled(), 422, 'Data Protection is switched off in Settings.');
        abort_unless(CrudWidget::query()->where('table_name', $d['table'])->exists(), 422, 'Save the screen first.');
        abort_unless(in_array($d['table'], SchemaInspector::allowedTables(), true), 422, 'System table: view only.');
        $on = (bool) $d['on'];
        $registry = \App\Support\ColumnCrypt::registry();
        if ($on) {
            try {
                $schema = SchemaInspector::table($d['table'], true);
            } catch (SchemaChangeException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            if ($reason = CrudSchemaMapper::encryptReason($d['table'], $d['column'], $schema)) {
                return response()->json(['message' => $reason], 422);
            }
            $registry[$d['table']] = array_values(array_unique(array_merge($registry[$d['table']] ?? [], [$d['column']])));
        } else {
            $registry[$d['table']] = array_values(array_diff($registry[$d['table']] ?? [], [$d['column']]));
            if (! $registry[$d['table']]) {
                unset($registry[$d['table']]);
            }
        }

        return app(DataProtectionController::class)->apply($request, $registry);
    }

    /** GET ?table=&column= : the distinct values stored in a column (max 30), to fill the Status tab from real data. */
    public function values(Request $request)
    {
        $this->guard($request);
        $table = (string) $request->query('table', '');
        $col = (string) $request->query('column', '');
        abort_if(in_array($table, self::BLOCKED, true), 422, 'This table cannot have a data screen.');
        try {
            $schema = SchemaInspector::table($table, true);
        } catch (SchemaChangeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        abort_unless(isset($schema['columns'][$col]) && ! CrudSchemaMapper::isSecretColumn($col), 422, 'Unknown column.');

        $readOnly = ! in_array($table, SchemaInspector::allowedTables(), true);
        $q = isset($schema['columns']['company_id'])
            ? CompanyDB::table($table)
            : DB::connection($readOnly ? TenantManager::centralName() : TenantManager::connectionName())->table($table);
        if (isset($schema['columns']['deleted_at'])) {
            $q->whereNull($table.'.deleted_at');
        }
        // $table and $col were just matched against the real table, so they are safe identifiers here.
        $vals = $q->whereNotNull($table.'.'.$col)->distinct()->orderBy($table.'.'.$col)->limit(31)->pluck($table.'.'.$col)
            ->map(fn ($v) => (string) $v)->filter(fn ($v) => $v !== '' && mb_strlen($v) <= 100)->values();

        return response()->json(['values' => $vals->take(30)->all(), 'truncated' => $vals->count() > 30])->header('Cache-Control', 'no-store');
    }

    /**
     * POST {table, logic, rules[]} : how many rows would an "Only show rows" rule keep? Read-only; the rule is checked
     * like a saved one (real columns only, no secret / encrypted column, a value where one is needed) and counted with
     * the same scoped query the list uses. Returns {matched, total}.
     */
    public function conditionPreview(Request $request)
    {
        $this->guard($request);
        $table = (string) $request->input('table', '');
        abort_if(in_array($table, self::BLOCKED, true), 422, 'This table cannot have a data screen.');
        try {
            $schema = SchemaInspector::table($table, true);
        } catch (SchemaChangeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $names = array_values(array_filter(array_keys($schema['columns']), fn ($c) => ! CrudSchemaMapper::isSecretColumn($c) && ! \App\Support\ColumnCrypt::isEncrypted($table, $c)));
        $rules = CrudSchemaMapper::sanitizeRules((array) $request->input('rules', []), $names, 'rules');
        abort_unless($rules, 422, 'Add at least one line.');
        $cond = ['scope' => 'list_filter', 'target' => '', 'logic' => $request->input('logic') === 'OR' ? 'OR' : 'AND', 'rules' => $rules];

        $readOnly = ! in_array($table, SchemaInspector::allowedTables(), true);
        $base = fn () => isset($schema['columns']['company_id'])
            ? CompanyDB::table($table)
            : DB::connection($readOnly ? TenantManager::centralName() : TenantManager::connectionName())->table($table);
        $scoped = function () use ($base, $schema, $table) {
            $q = $base();
            if (isset($schema['columns']['deleted_at'])) {
                $q->whereNull($table.'.deleted_at');
            }

            return $q;
        };
        $matched = (int) CrudConditionEvaluator::applyToQuery($scoped(), [$cond])->count();

        return response()->json(['matched' => $matched, 'total' => (int) $scoped()->count()])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request)
    {
        $this->guard($request);

        return $this->save($request, new CrudWidget);
    }

    public function update(Request $request, int $id)
    {
        $this->guard($request);

        return $this->save($request, CrudWidget::findOrFail($id));
    }

    public function destroy(Request $request, int $id)
    {
        $this->guard($request);
        $w = CrudWidget::findOrFail($id);
        DB::transaction(function () use ($w) {
            $w->delete();
            DataScreenMenu::remove($w->menu_key);
        });
        CrudRuntime::forgetSchema($w->table_name);
        SchemaAudit::record($request, 'crud', 'widget_deleted', "Data screen deleted: {$w->title} ({$w->table_name})", ['slug' => $w->slug], ActivityLogger::INFO);

        return response()->json(['ok' => true]);
    }

    /** Rules of the screen title (= its menu name): unique, and not another sidebar item. */
    private function titleRules(CrudWidget $w): array
    {
        return ['required', 'string', 'max:100', Rule::unique('crud_widgets', 'title')->ignore($w->id), function ($attr, $value, $fail) use ($w) {
            // The title is the menu name: it must not repeat another sidebar item (this screen's own item is fine).
            $clash = MenuItem::where('label', trim($value))->when($w->menu_key, fn ($q) => $q->where('menu_key', '!=', $w->menu_key))->exists();
            if ($clash) {
                $fail('A menu item with this name already exists. Pick a different title.');
            }
        }];
    }

    /** Rules of the URL name: letters/digits/dashes, unique, and not used by a menu item. */
    private function slugRules(CrudWidget $w): array
    {
        return ['required', 'string', 'max:55', 'regex:/^[a-z0-9][a-z0-9-]*$/', Rule::unique('crud_widgets', 'slug')->ignore($w->id), function ($attr, $value, $fail) use ($w) {
            $key = DataScreenMenu::keyFor($value);
            $clash = MenuItem::withTrashed()->where(fn ($q) => $q->where('menu_key', $key)->orWhere('route', DataScreenMenu::route($value)))
                ->when($w->menu_key, fn ($q) => $q->where('menu_key', '!=', $w->menu_key))->exists();
            if ($clash) {
                $fail('This URL name is already used by a menu item.');
            }
        }];
    }

    /** GET ?title=&slug=&id= : is this title / URL name free? Same rules as saving, so what says "available" saves. */
    public function check(Request $request)
    {
        $this->guard($request);
        $w = $request->integer('id') ? CrudWidget::findOrFail($request->integer('id')) : new CrudWidget;
        $out = [];
        foreach (['title', 'slug'] as $k) {
            $v = trim((string) $request->query($k, ''));
            if ($v === '') {
                continue;
            }
            $val = \Illuminate\Support\Facades\Validator::make([$k => $v], [$k => $this->{$k.'Rules'}($w)]);
            $out[$k] = $val->fails() ? ['ok' => false, 'message' => $val->errors()->first($k)] : ['ok' => true];
        }

        return response()->json($out)->header('Cache-Control', 'no-store');
    }

    private function save(Request $request, CrudWidget $w)
    {
        $data = $request->validate([
            'title' => $this->titleRules($w),
            'slug' => $this->slugRules($w),
            'table_name' => ['required', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'config' => ['required', 'array'],
        ]);
        $table = $data['table_name'];
        if (in_array($table, self::BLOCKED, true)) {
            throw ValidationException::withMessages(['table_name' => 'This table cannot have a data screen.']);
        }
        try {
            $schema = SchemaInspector::table($table, true);
        } catch (SchemaChangeException $e) {
            throw ValidationException::withMessages(['table_name' => $e->getMessage()]);
        }
        $config = CrudSchemaMapper::sanitize($table, $data['config'], $schema['columns']);
        // A table outside the schema whitelist (users, roles, companies, menus...) is read-only: whatever was sent, nothing can change it.
        if (! in_array($table, SchemaInspector::allowedTables(), true)) {
            $config = $this->lockReadOnly($config);
        }
        $this->guardSync($table, $schema['columns'], $config, $w);
        $isNew = ! $w->exists;
        $previousMenu = $isNew ? null : ($w->config['menu'] ?? ['icon' => 'table', 'section' => DataScreenMenu::SECTION, 'position' => 'last']);

        $w->fill([
            'title' => $data['title'], 'slug' => $data['slug'], 'table_name' => $table,
            'primary_key' => CrudSchemaMapper::primaryKey($schema['indexes'], $schema['columns']),
            'per_page' => (int) ($data['per_page'] ?? 25), 'is_active' => (bool) ($data['is_active'] ?? true), 'config' => $config,
        ]);
        if ($isNew) {
            $w->created_by = $request->user()?->id;
        }
        $w->save();
        DataScreenMenu::sync($w, $previousMenu);
        CrudRuntime::forgetSchema($table);
        SchemaAudit::record($request, 'crud', $isNew ? 'widget_created' : 'widget_updated', ($isNew ? 'Data screen created: ' : 'Data screen updated: ')."{$w->title} ({$table})", ['slug' => $w->slug], ActivityLogger::INFO);

        return response()->json(['ok' => true, 'id' => $w->id, 'slug' => $w->slug]);
    }

    /** Parent menus a screen can sit under: the existing sections ("Data" always offered). @return list<string> */
    private function menuSections(): array
    {
        $names = MenuItem::query()->distinct()->orderBy('section')->pluck('section')->map(fn ($s) => (string) $s)->filter()->values()->all();

        return array_values(array_unique(array_merge([DataScreenMenu::SECTION], $names)));
    }

    /** Add / edit / delete, bulk status and sync all off. */
    private function lockReadOnly(array $config): array
    {
        $config['actions'] = ['create' => false, 'edit' => false, 'delete' => false];
        $config['toggles'] = [];
        $config['bulk_delete'] = false;
        if (! empty($config['status'])) {
            $config['status']['bulk_change'] = false;
        }
        foreach (['erply_pull', 'shopify_push'] as $k) {
            $config['sync'][$k]['enabled'] = false;
        }

        return $config;
    }

    /**
     * A sync switch may only be turned ON while Settings allow it (Erply / Shopify configured, entity switch on).
     * A switch that was already saved on is left alone, so a screen is never broken by a Settings change.
     */
    private function guardSync(string $table, array $columns, array $config, CrudWidget $w): void
    {
        $gate = DataStudioSyncGate::for($table, $columns);
        foreach (['erply_pull' => 'pull', 'shopify_push' => 'push'] as $key => $cap) {
            $wasOn = (bool) ($w->config['sync'][$key]['enabled'] ?? false);
            if (($config['sync'][$key]['enabled'] ?? false) && ! $wasOn && ! $gate[$cap]['available']) {
                throw ValidationException::withMessages(["config.sync.$key" => $gate[$cap]['reason'] ?: 'This table cannot sync.']);
            }
        }
    }

    /** @return list<array<string,mixed>> */
    private function widgetList(): array
    {
        $rows = SchemaInspector::tableRows(true);

        return CrudWidget::query()->orderBy('title')->get()
            ->map(function ($w) use ($rows) {
                // Effective sync (saved switch AND Settings allow it); a table that no longer exists just shows no sync.
                try {
                    $sync = (new CrudRuntime($w))->sync();
                } catch (\Throwable) {
                    $sync = ['erply_pull' => ['enabled' => false, 'paused' => null], 'shopify_push' => ['enabled' => false, 'paused' => null]];
                }

                return [
                    'id' => $w->id, 'slug' => $w->slug, 'title' => $w->title, 'table_name' => $w->table_name, 'is_active' => $w->is_active,
                    'rows' => $rows[$w->table_name] ?? 0,
                    'columns' => count($w->config['columns'] ?? []),
                    'push' => $sync['shopify_push']['enabled'], 'push_paused' => $sync['shopify_push']['paused'],
                    'pull' => $sync['erply_pull']['enabled'], 'pull_paused' => $sync['erply_pull']['paused'],
                    'status' => (bool) ($w->config['status'] ?? false),
                ];
            })->all();
    }

    /** Saved settings win; columns added to the table since are appended with their defaults. */
    private function merge(array $default, array $saved): array
    {
        $defaults = array_column($default['columns'], null, 'name');
        $cols = [];
        // The saved order (drag and drop in the builder) wins; columns added to the table since come last.
        foreach ($saved['columns'] ?? [] as $c) {
            if (isset($defaults[$c['name']])) {
                // A column saved before "Add / Edit / Both" existed keeps what its old Form flag said.
                $c['form_in'] ??= ($c['show_in_form'] ?? false) ? 'both' : 'none';
                $cols[] = $c + $defaults[$c['name']];
                unset($defaults[$c['name']]);
            }
        }
        foreach ($defaults as $d) {
            $cols[] = array_merge($d, ['show_in_list' => false, 'show_in_form' => false, 'form_in' => 'none']);
        }
        $default['columns'] = $cols;
        foreach (['actions', 'status', 'conditions', 'conditions_enabled', 'form', 'view', 'bulk_delete', 'menu', 'counts', 'analytics', 'live', 'toggles'] as $k) {
            if (array_key_exists($k, $saved)) {
                $default[$k] = $saved[$k];
            }
        }
        foreach (['erply_pull', 'shopify_push'] as $k) {
            if (isset($saved['sync'][$k]['enabled'])) {
                $default['sync'][$k]['enabled'] = (bool) $saved['sync'][$k]['enabled'];
            }
        }

        return $default;
    }

    /** @return list<array{value:string,label:string}> */
    private function tables(): array
    {
        $rows = SchemaInspector::tableRows(true);
        $editable = SchemaInspector::allowedTables();
        $out = [];
        foreach (SchemaInspector::baseTables() as $t) {
            if (! in_array($t, self::BLOCKED, true)) {
                $out[] = ['value' => $t, 'label' => $t.' ('.number_format($rows[$t] ?? 0).' rows)'.(in_array($t, $editable, true) ? '' : ' · read-only')];
            }
        }

        return $out;
    }
}
