<?php

namespace Modules\Settings\Services;

use Illuminate\Validation\ValidationException;

/**
 * Turns the columns of an existing table into a default CRUD widget config, and cleans a config coming from the
 * builder UI. Only column names that really exist in the table survive, so a saved config can never point at
 * anything else (CrudRuntime trusts it for that reason).
 */
class CrudSchemaMapper
{
    public const FIELD_TYPES = ['text', 'textarea', 'number', 'switch', 'date', 'datetime', 'select', 'json'];

    public const OPS = ['=', '!=', '>', '<', 'in', 'not_in', 'like', 'null', 'not_null'];

    public const SCOPES = ['list_filter', 'row_action', 'field_visible', 'validation'];

    /** Columns the form never edits: set by the database / the app. */
    public const AUTO_COLUMNS = ['created_at', 'updated_at', 'deleted_at', 'company_id', 'created_by', 'updated_by', 'deleted_by'];

    /** Never shown or edited from a generic screen. */
    /**
     * Tables that never appear in Data Studio: they hold credentials (`settings` / `app_settings` keep the Erply and Shopify
     * keys as rows), session / queue payloads or raw API traffic. Every other table can have a screen; the ones outside
     * SchemaInspector::allowedTables() (users, roles, companies, menus...) are read-only.
     */
    /**
     * Why a column cannot be stored encrypted (null = it can). Encryption turns the column into TEXT and replaces searching by
     * hashes, so it must be plain text that nothing joins, compares or enforces on.
     *
     * @param  array<string,array>  $schema  SchemaInspector::table()
     */
    public static function encryptReason(string $table, string $column, array $schema): ?string
    {
        if (in_array($table, self::BLOCKED_TABLES, true) || $table === 'users') {
            return 'This table cannot be encrypted.';
        }
        $meta = $schema['columns'][$column] ?? null;
        if (! $meta) {
            return 'Column not found.';
        }
        if (! preg_match('/^(var)?char|text$|^(tiny|medium|long)text/i', trim((string) $meta['type']))) {
            return 'Only text columns can be encrypted.';
        }
        if (self::isSecretColumn($column)) {
            return 'Passwords and keys are already protected.';
        }
        if (isset($schema['fks'][$column])) {
            return 'A linked (foreign key) column cannot be encrypted.';
        }
        foreach ($schema['indexes'] as $idx) {
            if (in_array($column, $idx['columns'] ?? [], true) && (! empty($idx['primary']) || ! empty($idx['unique']))) {
                return 'A column in a primary / unique key cannot be encrypted.';
            }
        }

        return null;
    }

    public const BLOCKED_TABLES = ['settings', 'app_settings', 'api_payloads', 'sessions', 'password_reset_tokens', 'personal_access_tokens',
        'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'crud_widgets'];

    /** Column names that are never shown, edited or searched (passwords, tokens, keys, 2FA secrets). */
    public static function isSecretColumn(string $name): bool
    {
        $n = strtolower($name);

        return in_array($n, self::SECRET, true) || (bool) preg_match('/(password|passwd|token|secret|api_?key|private_?key|two_factor|recovery_code)/', $n);
    }

    public const SECRET = ['password', 'remember_token', 'api_token', 'token', 'secret', 'access_token', 'refresh_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    public const STATUS_PRESETS = [
        'sync' => [['pending', 'Pending', 'warning'], ['synced', 'Synced', 'success'], ['failed', 'Failed', 'danger'], ['skipped', 'Skipped', 'secondary']],
        'active' => [['active', 'Active', 'success'], ['inactive', 'Inactive', 'secondary']],
    ];

    /** Tables that can push / pull. Empty since the ERPLY and Shopify integrations were removed (kept so the config shape is unchanged). */
    public const SYNC_TABLES = [];

    /** @param array<string,array> $columns SchemaInspector::table()['columns'] */
    public static function defaultConfig(string $table, array $columns, array $indexes = [], array $refs = []): array
    {
        $pk = self::primaryKey($indexes, $columns);
        $cols = [];
        foreach ($columns as $name => $c) {
            if (self::isSecretColumn($name)) {
                continue;
            }
            $type = self::fieldType($name, $c['type']);
            $auto = $name === $pk || in_array($name, self::AUTO_COLUMNS, true) || str_contains($c['extra'], 'GENERATED');
            $cols[] = [
                'name' => $name,
                'label' => ucfirst(str_replace('_', ' ', $name)),
                'field_type' => $type,
                'show_in_list' => ! in_array($type, ['textarea', 'json'], true) && ! in_array($name, ['company_id', 'deleted_at'], true),
                'show_in_form' => ! $auto,
                'form_in' => $auto ? 'none' : 'both',
                'required' => ! $c['nullable'] && $c['default'] === null && ! $auto && ! str_contains($c['extra'], 'auto_increment'),
                'searchable' => in_array($type, ['text', 'textarea'], true),
                'filterable' => CrudFilter::defaultFor($name, $type) && ! in_array($name, ['deleted_at', 'company_id'], true),
                'sortable' => true,
                'readonly' => $auto,
                'options' => $type === 'select' ? self::enumValues($c['type']) : [],
                'ref' => $name === $pk ? null : ($refs[$name] ?? null),
            ];
        }

        $statusCol = self::guessStatusColumn($columns);
        $sync = self::SYNC_TABLES[$table] ?? null;

        return [
            'columns' => $cols,
            'actions' => ['create' => true, 'edit' => true, 'delete' => true],
            'status' => $statusCol ? ['column' => $statusCol, 'values' => self::presetFor($columns[$statusCol]['type']), 'default' => null, 'bulk_change' => true] : null,
            'conditions' => [],
            'conditions_enabled' => true,
            'form' => ['add' => 'modal', 'edit' => 'modal'],
            'view' => 'modal',
            'bulk_delete' => false,
            'menu' => ['icon' => 'table', 'section' => 'Data', 'position' => 'last'],
            'counts' => ['show' => true, 'items' => [], 'custom' => [], 'icons' => [], 'size' => 'compact'],
            'analytics' => self::ANALYTICS_DEFAULT,
            'live' => ['counts' => true, 'list' => true],
            'toggles' => [],
            'sync' => [
                'erply_pull' => ['enabled' => false, 'entity' => $sync['pull'] ?? null],
                'shopify_push' => ['enabled' => false, 'entity' => $sync['push'] ?? null],
            ],
            'can_sync' => [
                'erply_pull' => (bool) ($sync['pull'] ?? null) && isset($columns[$sync['erply_id']]),
                'shopify_push' => (bool) ($sync['push'] ?? null) && isset($columns['shopify_sync_status']),
            ],
        ];
    }

    /** Label column candidates of a linked table, best first. */
    public const LABEL_COLUMNS = ['name', 'title', 'label', 'username', 'company_name', 'full_name', 'email', 'code', 'sku', 'slug'];

    /**
     * Which columns of $table point at another table, and what to show for them: a real foreign key, else the
     * `<name>_id` / created_by naming convention (user_id -> users, company_id -> companies). Only tables that exist,
     * are not blocked, and have a readable label column are offered. Read-only (information_schema).
     *
     * @param  array  $schema  SchemaInspector::table($table, true)
     * @return array<string,array{table:string,key:string,label_col:string}>
     */
    public static function guessRefs(string $table, array $schema): array
    {
        $tables = array_flip(SchemaInspector::baseTables());
        $pk = self::primaryKey($schema['indexes'], $schema['columns']);
        $out = [];
        $seen = [];
        foreach (array_keys($schema['columns']) as $col) {
            if ($col === $pk || self::isSecretColumn($col)) {
                continue;
            }
            $target = $schema['fks'][$col] ?? null;
            if (! $target) {
                $target = self::conventionTarget($col, $tables);
            }
            if (! $target || ! isset($tables[$target['table']]) || in_array($target['table'], self::BLOCKED_TABLES, true)) {
                continue;
            }
            try {
                $seen[$target['table']] ??= SchemaInspector::table($target['table'], true)['columns'];
            } catch (\Throwable) {
                continue;
            }
            $label = self::guessLabelColumn($seen[$target['table']], $target['key']);
            if ($label !== null && isset($seen[$target['table']][$target['key']])) {
                $out[$col] = ['table' => $target['table'], 'key' => $target['key'], 'label_col' => $label];
            }
        }

        return $out;
    }

    /** @return array{table:string,key:string}|null */
    private static function conventionTarget(string $col, array $tables): ?array
    {
        $alias = ['created_by' => 'users', 'updated_by' => 'users', 'deleted_by' => 'users', 'owner_id' => 'users'];
        if (isset($alias[$col])) {
            return ['table' => $alias[$col], 'key' => 'id'];
        }
        if (! preg_match('/^([a-z][a-z0-9_]*)_id$/', $col, $m)) {
            return null;
        }
        $base = $m[1];
        $plural = str_ends_with($base, 'y') ? substr($base, 0, -1).'ies' : (str_ends_with($base, 's') ? $base.'es' : $base.'s');
        foreach ([$plural, $base.'s', $base] as $t) {
            if (isset($tables[$t])) {
                return ['table' => $t, 'key' => 'id'];
            }
        }

        return null;
    }

    public static function guessLabelColumn(array $columns, string $key): ?string
    {
        foreach (self::LABEL_COLUMNS as $c) {
            if (isset($columns[$c]) && $c !== $key && ! self::isSecretColumn($c)) {
                return $c;
            }
        }

        return null;
    }

    /**
     * A linked-table setting from the UI, checked against the real database: the table exists and is not blocked,
     * the key and label columns exist and the label is not a secret column.
     *
     * @return array{table:string,key:string,label_col:string}|null
     */
    public static function sanitizeRef(mixed $in, string $table, string $field): ?array
    {
        if (! is_array($in) || empty($in['table'])) {
            return null;
        }
        $t = strtolower((string) $in['table']);
        $key = (string) ($in['key'] ?? 'id');
        $label = (string) ($in['label_col'] ?? '');
        if (in_array($t, self::BLOCKED_TABLES, true) || ! in_array($t, SchemaInspector::baseTables(), true)) {
            throw ValidationException::withMessages([$field => "Linked table \"$t\" is not available."]);
        }
        $cols = SchemaInspector::table($t, true)['columns'];
        if (! isset($cols[$key]) || ! isset($cols[$label]) || self::isSecretColumn($label) || self::isSecretColumn($key)) {
            throw ValidationException::withMessages([$field => "Linked table \"$t\" has no such key or display column."]);
        }

        return ['table' => $t, 'key' => $key, 'label_col' => $label];
    }

    public static function primaryKey(array $indexes, array $columns): string
    {
        $pk = $indexes['PRIMARY']['columns'][0] ?? null;

        return $pk && isset($columns[$pk]) ? $pk : (isset($columns['id']) ? 'id' : (string) array_key_first($columns));
    }

    public static function fieldType(string $name, string $dbType): string
    {
        $t = strtolower($dbType);
        if ($t === 'tinyint(1)') {
            return 'switch';
        }
        if (str_starts_with($t, 'enum(')) {
            return 'select';
        }
        if (preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double)/', $t)) {
            return 'number';
        }
        if (str_starts_with($t, 'datetime') || str_starts_with($t, 'timestamp')) {
            return 'datetime';
        }
        if (str_starts_with($t, 'date')) {
            return 'date';
        }
        if (str_starts_with($t, 'json')) {
            return 'json';
        }
        if (preg_match('/(text|blob)/', $t)) {
            return 'textarea';
        }

        return 'text';
    }

    /** @return list<array{value:string,label:string}> */
    public static function enumValues(string $dbType): array
    {
        if (! preg_match('/^enum\((.*)\)$/i', $dbType, $m)) {
            return [];
        }
        preg_match_all("/'((?:[^']|'')*)'/", $m[1], $all);

        return array_map(fn ($v) => ['value' => str_replace("''", "'", $v), 'label' => str_replace("''", "'", $v)], $all[1]);
    }

    private static function guessStatusColumn(array $columns): ?string
    {
        foreach (['shopify_sync_status', 'sync_status', 'status'] as $c) {
            if (isset($columns[$c])) {
                return $c;
            }
        }

        return null;
    }

    private static function presetFor(string $dbType): array
    {
        $enum = self::enumValues($dbType);
        $colors = ['pending' => 'warning', 'synced' => 'success', 'failed' => 'danger', 'skipped' => 'secondary', 'active' => 'success', 'inactive' => 'secondary'];
        if ($enum) {
            return array_map(fn ($o) => ['value' => $o['value'], 'label' => ucfirst($o['value']), 'color' => $colors[$o['value']] ?? 'secondary'], $enum);
        }
        $p = self::STATUS_PRESETS['sync'];

        return array_map(fn ($r) => ['value' => $r[0], 'label' => $r[1], 'color' => $r[2]], $p);
    }

    /**
     * Clean a config from the UI against the real columns of the table.
     *
     * @param  array<string,array>  $columns  SchemaInspector::table()['columns']
     *
     * @throws ValidationException
     */
    public static function sanitize(string $table, array $in, array $columns): array
    {
        $names = array_keys($columns);
        $cols = [];
        foreach ((array) ($in['columns'] ?? []) as $i => $c) {
            $name = (string) ($c['name'] ?? '');
            if (! in_array($name, $names, true) || self::isSecretColumn($name)) {
                throw ValidationException::withMessages(["config.columns.$i.name" => "Column \"$name\" does not exist in $table."]);
            }
            $type = (string) ($c['field_type'] ?? 'text');
            if (! in_array($type, self::FIELD_TYPES, true)) {
                throw ValidationException::withMessages(["config.columns.$i.field_type" => "Unknown field type \"$type\"."]);
            }
            $opts = [];
            foreach (array_slice((array) ($c['options'] ?? []), 0, 100) as $o) {
                $v = is_array($o) ? (string) ($o['value'] ?? '') : (string) $o;
                if ($v !== '') {
                    $opts[] = ['value' => mb_substr($v, 0, 190), 'label' => mb_substr(is_array($o) ? (string) ($o['label'] ?? $v) : $v, 0, 190)];
                }
            }
            $cols[] = [
                'name' => $name,
                'label' => mb_substr(trim((string) ($c['label'] ?? '')) ?: $name, 0, 80),
                'field_type' => $type,
                'show_in_list' => (bool) ($c['show_in_list'] ?? false),
                'show_in_form' => self::formIn($c + ['show_in_form' => false]) !== 'none',
                'form_in' => self::formIn($c + ['show_in_form' => false], "config.columns.$i.form_in"),
                'required' => (bool) ($c['required'] ?? false),
                'searchable' => (bool) ($c['searchable'] ?? false),
                'filterable' => (bool) ($c['filterable'] ?? CrudFilter::defaultFor($name, $type)),
                'sortable' => (bool) ($c['sortable'] ?? true),
                'readonly' => (bool) ($c['readonly'] ?? false),
                'options' => $opts,
                'ref' => self::sanitizeRef($c['ref'] ?? null, $table, "config.columns.$i.ref"),
            ];
        }
        if (! $cols) {
            throw ValidationException::withMessages(['config.columns' => 'Select at least one column.']);
        }
        $colNames = array_column($cols, 'name');

        $status = null;
        if (! empty($in['status']['column'])) {
            $sc = (string) $in['status']['column'];
            if (! in_array($sc, $names, true)) {
                throw ValidationException::withMessages(['config.status.column' => "Status column \"$sc\" does not exist."]);
            }
            $vals = [];
            foreach (array_slice((array) ($in['status']['values'] ?? []), 0, 30) as $v) {
                $value = (string) ($v['value'] ?? '');
                if ($value !== '') {
                    $color = (string) ($v['color'] ?? 'secondary');
                    $vals[] = [
                        'value' => mb_substr($value, 0, 100),
                        'label' => mb_substr((string) ($v['label'] ?? $value), 0, 60),
                        'color' => in_array($color, ['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'dark'], true) ? $color : 'secondary',
                    ];
                }
            }
            $status = ['column' => $sc, 'values' => $vals, 'default' => null, 'bulk_change' => (bool) ($in['status']['bulk_change'] ?? true)];
        }

        $conds = [];
        foreach (array_slice((array) ($in['conditions'] ?? []), 0, 30) as $i => $cond) {
            $scope = (string) ($cond['scope'] ?? '');
            if (! in_array($scope, self::SCOPES, true)) {
                throw ValidationException::withMessages(["config.conditions.$i.scope" => 'Unknown condition scope.']);
            }
            $rules = self::sanitizeRules((array) ($cond['rules'] ?? []), $names, "config.conditions.$i.rules");
            if (! $rules) {
                continue;
            }
            $target = (string) ($cond['target'] ?? '');
            if (in_array($scope, ['field_visible', 'validation'], true) && ! in_array($target, $colNames, true)) {
                throw ValidationException::withMessages(["config.conditions.$i.target" => 'Pick the column this condition applies to.']);
            }
            if ($scope === 'row_action' && ! in_array($target, ['edit', 'delete', 'push', 'pull'], true)) {
                throw ValidationException::withMessages(["config.conditions.$i.target" => 'Pick the action this condition applies to.']);
            }
            $conds[] = ['scope' => $scope, 'target' => $scope === 'list_filter' ? '' : $target, 'logic' => ($cond['logic'] ?? 'AND') === 'OR' ? 'OR' : 'AND', 'rules' => $rules];
        }

        $sync = self::SYNC_TABLES[$table] ?? null;
        $push = (bool) ($in['sync']['shopify_push']['enabled'] ?? false);
        $pull = (bool) ($in['sync']['erply_pull']['enabled'] ?? false);
        if ($push && (! ($sync['push'] ?? null) || ! isset($columns['shopify_sync_status']))) {
            throw ValidationException::withMessages(['config.sync.shopify_push' => 'This table cannot be pushed to Shopify.']);
        }
        if ($pull && (! ($sync['pull'] ?? null) || ! isset($columns[$sync['erply_id']]))) {
            throw ValidationException::withMessages(['config.sync.erply_pull' => 'This table cannot be pulled from Erply.']);
        }

        return [
            'columns' => $cols,
            'actions' => [
                'create' => (bool) ($in['actions']['create'] ?? true),
                'edit' => (bool) ($in['actions']['edit'] ?? true),
                'delete' => (bool) ($in['actions']['delete'] ?? true),
            ],
            'status' => $status,
            'conditions' => $conds,
            'conditions_enabled' => (bool) ($in['conditions_enabled'] ?? true),
            'form' => self::sanitizeForm($in['form'] ?? []),
            'view' => self::sanitizeView($in['view'] ?? 'modal'),
            'bulk_delete' => (bool) ($in['bulk_delete'] ?? false),
            'menu' => self::sanitizeMenu($in['menu'] ?? []),
            'counts' => self::sanitizeCounts($in['counts'] ?? [], $status, $names),
            'analytics' => self::sanitizeAnalytics((array) ($in['analytics'] ?? []), $cols, $status, $table),
            'live' => ['counts' => (bool) ($in['live']['counts'] ?? true), 'list' => (bool) ($in['live']['list'] ?? true)],
            'toggles' => self::sanitizeToggles($in['toggles'] ?? [], $cols, $status),
            'sync' => [
                'erply_pull' => ['enabled' => $pull, 'entity' => $sync['pull'] ?? null],
                'shopify_push' => ['enabled' => $push, 'entity' => $sync['push'] ?? null],
            ],
        ];
    }

    public const FORM_MODES = ['modal', 'page'];

    public const FORM_IN = ['none', 'add', 'edit', 'both'];

    /**
     * In which form a column shows: none | add | edit | both. A column saved before this option existed follows its
     * old `show_in_form` flag (true = both).
     *
     * @throws ValidationException when the value is not one of FORM_IN and $field names where to report it
     */
    public static function formIn(array $c, ?string $field = null): string
    {
        $v = $c['form_in'] ?? (($c['show_in_form'] ?? false) ? 'both' : 'none');
        if (! in_array($v, self::FORM_IN, true)) {
            if ($field === null) {
                return 'none';
            }
            throw ValidationException::withMessages([$field => 'Form is one of: not shown, Add, Edit, Both.']);
        }

        return $v;
    }

    /** Does the column show in the Add ($mode = 'add') or Edit ('edit') form? */
    public static function inForm(array $c, string $mode): bool
    {
        $f = self::formIn($c);

        return $f === 'both' || $f === $mode;
    }

    /** @return array{add:string,edit:string} how the Add / Edit form opens (default: modal) */
    public static function sanitizeForm(array $in): array
    {
        $out = [];
        foreach (['add', 'edit'] as $k) {
            $v = (string) ($in[$k] ?? 'modal');
            if (! in_array($v, self::FORM_MODES, true)) {
                throw ValidationException::withMessages(["config.form.$k" => 'Choose Modal or Separate page.']);
            }
            $out[$k] = $v;
        }

        return $out;
    }

    public const VIEW_MODES = ['modal', 'page', 'off'];

    /** How the row details (View) open: modal | page | off. */
    public static function sanitizeView(mixed $v): string
    {
        $v = is_string($v) ? $v : '';
        if (! in_array($v, self::VIEW_MODES, true)) {
            throw ValidationException::withMessages(['config.view' => 'Row details open in a Modal, a Separate page, or are Off.']);
        }

        return $v;
    }

    /**
     * Rule lines ({column, op, value}): the column must be a real one, the operator a known one, the value filled in
     * (except "is empty" / "has a value"). Used by the Conditions tab and by custom counts.
     *
     * @param  list<string>  $names
     * @return list<array{column:string,op:string,value:string}>
     */
    public static function sanitizeRules(array $in, array $names, string $path): array
    {
        $rules = [];
        foreach (array_slice($in, 0, 10) as $j => $r) {
            $col = (string) ($r['column'] ?? '');
            $op = (string) ($r['op'] ?? '=');
            if (! in_array($col, $names, true) || ! in_array($op, self::OPS, true)) {
                throw ValidationException::withMessages(["$path.$j" => 'Rule uses an unknown column or operator.']);
            }
            $value = mb_substr((string) ($r['value'] ?? ''), 0, 500);
            if (! in_array($op, ['null', 'not_null'], true) && trim($value) === '') {
                throw ValidationException::withMessages(["$path.$j" => 'Enter a value for this rule (or use "is empty" / "is not empty").']);
            }
            $rules[] = ['column' => $col, 'op' => $op, 'value' => $value];
        }

        return $rules;
    }

    public const ANALYTICS_DEFAULT = ['enabled' => false, 'label' => '', 'date' => '', 'group' => [], 'sum' => [], 'filters' => [], 'columns' => [], 'blocks' => ['count' => true, 'chart' => true, 'table' => true], 'style' => 'bar', 'rows' => 10];

    /**
     * "Show this screen in Analytics": which columns the report tracks. Every column must be one of the screen's own
     * (already sanitised) columns of a fitting type, and never an encrypted one. Bad picks are dropped quietly.
     *
     * @param  list<array>  $cols    the sanitised config columns
     * @return array{enabled:bool,label:string,date:string,group:list<string>,sum:list<string>,filters:list<string>,columns:list<string>}
     */
    public static function sanitizeAnalytics(array $in, array $cols, ?array $status, string $table): array
    {
        $byName = [];
        foreach ($cols as $c) {
            if (! \App\Support\ColumnCrypt::isEncrypted($table, $c['name'])) {
                $byName[$c['name']] = $c['field_type'] ?? 'text';
            }
        }
        $sc = $status['column'] ?? null;
        $pick = function ($list, array $types, int $max, bool $withStatus = false) use ($byName, $sc) {
            $out = [];
            foreach ((array) $list as $n) {
                $n = (string) $n;
                if (isset($byName[$n]) && (in_array($byName[$n], $types, true) || ($withStatus && $n === $sc)) && ! in_array($n, $out, true)) {
                    $out[] = $n;
                }
            }

            return array_slice($out, 0, $max);
        };
        $date = (string) ($in['date'] ?? '');

        return [
            'enabled' => (bool) ($in['enabled'] ?? false),
            'label' => mb_substr(trim((string) ($in['label'] ?? '')), 0, 60),
            'date' => (isset($byName[$date]) && in_array($byName[$date], ['date', 'datetime'], true)) ? $date : '',
            'group' => $pick($in['group'] ?? [], ['select', 'switch', 'text'], 3, true),
            'sum' => $pick($in['sum'] ?? [], ['number'], 3),
            'filters' => $pick($in['filters'] ?? [], ['select', 'switch'], 4, true),
            'columns' => $pick($in['columns'] ?? [], self::FIELD_TYPES, 6),
            // which kinds of block the report shows, and how they look
            'blocks' => ['count' => (bool) ($in['blocks']['count'] ?? true), 'chart' => (bool) ($in['blocks']['chart'] ?? true), 'table' => (bool) ($in['blocks']['table'] ?? true)],
            'style' => ($in['style'] ?? 'bar') === 'donut' ? 'donut' : 'bar',
            'rows' => max(5, min(20, (int) ($in['rows'] ?? 10))),
        ];
    }

    public const COUNT_COLORS = ['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'dark'];
    /** Width of the count cards on the list: compact, medium, wide, or fill (equal cards across the whole row). */
    public const COUNT_SIZES = ['compact', 'medium', 'wide', 'fill'];

    public const MAX_CUSTOM_COUNTS = 12;

    /**
     * The count block on the record page: shown or not, and which cards ("total" + status values; empty = all).
     * A value that is no longer a status value is dropped quietly (statuses can be edited after the choice was made).
     *
     * Custom counts ({id,label,color,logic,rules}) are cards the admin defines with a rule; their key is "c_<id>".
     *
     * @param  list<string>  $names  the table's real columns
     * @return array{show:bool,items:list<string>,custom:list<array>,icons:array<string,string>}
     */
    public static function sanitizeCounts(array $in, ?array $status, array $names = []): array
    {
        $custom = [];
        $ids = [];
        foreach (array_slice((array) ($in['custom'] ?? []), 0, self::MAX_CUSTOM_COUNTS) as $i => $c) {
            $label = trim(mb_substr((string) ($c['label'] ?? ''), 0, 40));
            if ($label === '') {
                throw ValidationException::withMessages(["config.counts.custom.$i" => 'Give each custom count a name.']);
            }
            $id = strtolower(preg_replace('/[^a-z0-9_]/i', '', (string) ($c['id'] ?? ''))) ?: 'n'.($i + 1);
            $id = mb_substr($id, 0, 20);
            while (isset($ids[$id])) {
                $id .= 'x';
            }
            $ids[$id] = true;
            $rules = self::sanitizeRules((array) ($c['rules'] ?? []), $names, "config.counts.custom.$i.rules");
            if (! $rules) {
                throw ValidationException::withMessages(["config.counts.custom.$i" => "Add at least one rule to the count \"$label\"."]);
            }
            $color = (string) ($c['color'] ?? 'primary');
            $custom[] = [
                'id' => $id, 'label' => $label, 'color' => in_array($color, self::COUNT_COLORS, true) ? $color : 'primary',
                'logic' => ($c['logic'] ?? 'AND') === 'OR' ? 'OR' : 'AND', 'rules' => $rules,
            ];
        }

        $known = array_merge(
            array_map(fn ($v) => (string) ($v['value'] ?? ''), (array) ($status['values'] ?? [])),
            array_map(fn ($c) => 'c_'.$c['id'], $custom),
        );
        $items = array_values(array_unique(array_filter(
            array_map('strval', (array) ($in['items'] ?? [])),
            fn ($i) => $i === 'total' || in_array($i, $known, true),
        )));

        // One Bootstrap icon per card ("total", a status value or "c_<id>"); unknown keys and odd names are dropped.
        $icons = [];
        foreach ((array) ($in['icons'] ?? []) as $k => $name) {
            $name = strtolower(trim((string) $name));
            if (($k === 'total' || in_array((string) $k, $known, true)) && preg_match('/^[a-z0-9-]{1,60}$/', $name)) {
                $icons[(string) $k] = $name;
            }
        }

        $size = (string) ($in['size'] ?? 'compact');

        return ['show' => (bool) ($in['show'] ?? true), 'items' => $items, 'custom' => $custom, 'icons' => $icons, 'size' => in_array($size, self::COUNT_SIZES, true) ? $size : 'compact'];
    }

    /** @return array{icon:string,section:string,position:string} where the screen's menu item goes */
    public static function sanitizeMenu(array $in): array
    {
        $icon = strtolower(trim((string) ($in['icon'] ?? 'table'))) ?: 'table';
        if (! preg_match('/^[a-z0-9-]{1,60}$/', $icon)) {
            throw ValidationException::withMessages(['config.menu.icon' => 'Use a Bootstrap icon name, e.g. table or box-seam.']);
        }
        $section = trim((string) ($in['section'] ?? '')) ?: 'Data';
        if (mb_strlen($section) > 60) {
            throw ValidationException::withMessages(['config.menu.section' => 'The parent menu name can have at most 60 characters.']);
        }
        $position = (string) ($in['position'] ?? 'last');
        if (! in_array($position, ['first', 'last'], true)) {
            throw ValidationException::withMessages(['config.menu.position' => 'Position is First or Last.']);
        }

        return ['icon' => $icon, 'section' => $section, 'position' => $position];
    }

    /**
     * Columns that get a one-click toggle in the list: Yes/No (switch) columns, or the status column; never a read-only one.
     *
     * @param  list<array>  $cols  sanitized config columns
     * @return list<string>
     */
    public static function sanitizeToggles(array $in, array $cols, ?array $status): array
    {
        $byName = array_column($cols, null, 'name');
        $out = [];
        foreach (array_slice((array) $in, 0, 20) as $name) {
            $name = (string) $name;
            $c = $byName[$name] ?? null;
            $ok = $c && ! $c['readonly'] && ($c['field_type'] === 'switch' || ($status && $status['column'] === $name));
            if (! $ok) {
                throw ValidationException::withMessages(['config.toggles' => "\"$name\" cannot be a quick toggle (only Yes/No columns and the status column, and not read-only ones)."]);
            }
            $out[] = $name;
        }

        return array_values(array_unique($out));
    }
}
