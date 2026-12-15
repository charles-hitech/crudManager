<?php

namespace Modules\Settings\Services;

use DateTime;
use Illuminate\Database\Query\Builder;

/**
 * The per-column filters of a data screen (what a user picks in the Filters panel), as a WHERE on the list query.
 *
 * Only columns that are `filterable` in the saved widget config are looked at; names in the request that are not
 * (or do not exist) are ignored, and a malformed value is dropped instead of raising an error. Values are always bound.
 * Input shape: `name => "text"` for text / select / switch, `name => ['from' => .., 'to' => ..]` for number / date / datetime.
 */
class CrudFilter
{
    /** Column types that always get a filter control by default; dates only for `created_at` (others are opt-in, see defaultFor). */
    public const DEFAULT_TYPES = ['select', 'switch'];

    /** Default for the Filter flag: select / switch columns, and the `created_at` date; every other date is opt-in. */
    public static function defaultFor(string $name, string $type): bool
    {
        return in_array($type, self::DEFAULT_TYPES, true) || ($name === 'created_at' && in_array($type, ['date', 'datetime'], true));
    }

    /** Whether a config column has a filter control (a widget saved before filters existed falls back to its type). */
    public static function isFilterable(array $c): bool
    {
        $name = (string) ($c['name'] ?? '');
        if (CrudSchemaMapper::isSecretColumn($name)) {
            return false;
        }

        return (bool) ($c['filterable'] ?? self::defaultFor($name, (string) ($c['field_type'] ?? '')));
    }

    /**
     * @param  list<array>  $columns  the widget's config columns
     * @param  array<string,mixed>  $input  request filters
     * @return int how many filters were applied
     */
    public static function apply(Builder $q, string $table, array $columns, array $input): int
    {
        $applied = 0;
        foreach ($columns as $c) {
            $name = (string) ($c['name'] ?? '');
            if ($name === '' || ! array_key_exists($name, $input) || ! self::isFilterable($c)) {
                continue;
            }
            $col = $table.'.'.$name;
            $v = $input[$name];

            switch ($c['field_type']) {
                case 'select':
                    $s = is_scalar($v) ? (string) $v : '';
                    $allowed = array_column($c['options'] ?? [], 'value');
                    if ($s !== '' && ($allowed === [] ? mb_strlen($s) <= 190 : in_array($s, $allowed, true))) {
                        $q->where($col, '=', $s);
                        $applied++;
                    }
                    break;
                case 'switch':
                    $b = is_scalar($v) ? filter_var((string) $v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
                    if ($b !== null && (string) $v !== '') {
                        $q->where($col, '=', $b ? 1 : 0);
                        $applied++;
                    }
                    break;
                case 'number':
                    $applied += self::range($q, $col, $v, fn ($x) => is_scalar($x) && is_numeric($x) ? (string) $x : null, fn ($x) => $x, fn ($x) => $x);
                    break;
                case 'date':
                    $applied += self::range($q, $col, $v, fn ($x) => self::day($x), fn ($x) => $x, fn ($x) => $x);
                    break;
                case 'datetime':
                    $applied += self::range($q, $col, $v, fn ($x) => self::day($x), fn ($x) => $x.' 00:00:00', fn ($x) => $x.' 23:59:59');
                    break;
                default: // text, textarea, json: contains
                    $s = is_scalar($v) ? trim((string) $v) : '';
                    if ($s !== '') {
                        $q->where($col, 'like', '%'.addcslashes(mb_substr($s, 0, 200), '%_\\').'%');
                        $applied++;
                    }
            }
        }

        return $applied;
    }

    /** from / to bounds; $clean returns the cleaned value or null (dropped), $lo / $hi adapt it to the column (e.g. whole days). */
    private static function range(Builder $q, string $col, mixed $v, \Closure $clean, \Closure $lo, \Closure $hi): int
    {
        if (! is_array($v)) {
            return 0;
        }
        $n = 0;
        $from = $clean($v['from'] ?? null);
        $to = $clean($v['to'] ?? null);
        if ($from !== null) {
            $q->where($col, '>=', $lo($from));
            $n++;
        }
        if ($to !== null) {
            $q->where($col, '<=', $hi($to));
            $n++;
        }

        return $n;
    }

    /** Strict Y-m-d or null. */
    private static function day(mixed $x): ?string
    {
        if (! is_string($x) || $x === '') {
            return null;
        }
        $d = DateTime::createFromFormat('!Y-m-d', $x);

        return $d && $d->format('Y-m-d') === $x ? $x : null;
    }
}
