<?php

namespace Modules\Settings\Services;

use Illuminate\Database\Query\Builder;

/**
 * One rule set, two uses: turn it into a WHERE on a query (list filter) or test it against a loaded row
 * (is this row action / field allowed). Columns and operators come from the saved, sanitized config only;
 * values are always bound.
 */
class CrudConditionEvaluator
{
    /** @param list<array> $conditions the widget's conditions */
    public static function forScope(array $conditions, string $scope, ?string $target = null): array
    {
        return array_values(array_filter($conditions, fn ($c) => ($c['scope'] ?? '') === $scope && ($target === null || ($c['target'] ?? '') === $target)));
    }

    /** Add every list_filter condition to the query: all conditions must hold (each one is AND / OR inside). */
    public static function applyToQuery(Builder $q, array $conditions): Builder
    {
        foreach (self::forScope($conditions, 'list_filter') as $cond) {
            $q->where(function ($w) use ($cond) {
                foreach ($cond['rules'] as $i => $r) {
                    $bool = ($cond['logic'] === 'OR' && $i > 0) ? 'or' : 'and';
                    self::rule($w, $r, $bool);
                }
            });
        }

        return $q;
    }

    private static function rule(Builder $w, array $r, string $bool): void
    {
        $c = $r['column'];
        $v = $r['value'];
        match ($r['op']) {
            '=' => $w->where($c, '=', $v, $bool),
            '!=' => $w->where(fn ($x) => $x->where($c, '!=', $v)->orWhereNull($c), null, null, $bool),
            '>' => $w->where($c, '>', $v, $bool),
            '<' => $w->where($c, '<', $v, $bool),
            'in' => $w->whereIn($c, self::list($v), $bool),
            'not_in' => $w->whereNotIn($c, self::list($v), $bool),
            'like' => $w->where($c, 'like', '%'.addcslashes($v, '%_\\').'%', $bool),
            'null' => $w->whereNull($c, $bool),
            'not_null' => $w->whereNotNull($c, $bool),
        };
    }

    /**
     * Does the row satisfy the conditions of this scope (and target)? No conditions = yes.
     * Several conditions of the same scope and target must all hold.
     */
    public static function passes(array $conditions, string $scope, ?string $target, array $row): bool
    {
        foreach (self::forScope($conditions, $scope, $target) as $cond) {
            $results = array_map(fn ($r) => self::test($r, $row), $cond['rules']);
            $ok = $cond['logic'] === 'OR' ? in_array(true, $results, true) : ! in_array(false, $results, true);
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    private static function test(array $r, array $row): bool
    {
        $have = $row[$r['column']] ?? null;
        $want = $r['value'];
        $s = $have === null ? null : (string) $have;

        return match ($r['op']) {
            '=' => $s !== null && $s === $want,
            '!=' => $s === null || $s !== $want,
            '>' => is_numeric($s) && is_numeric($want) ? (float) $s > (float) $want : ($s !== null && strcmp($s, $want) > 0),
            '<' => is_numeric($s) && is_numeric($want) ? (float) $s < (float) $want : ($s !== null && strcmp($s, $want) < 0),
            'in' => $s !== null && in_array($s, self::list($want), true),
            'not_in' => $s === null || ! in_array($s, self::list($want), true),
            'like' => $s !== null && $want !== '' && mb_stripos($s, $want) !== false,
            'null' => $s === null,
            'not_null' => $s !== null,
            default => false,
        };
    }

    /** @return list<string> */
    private static function list(string $v): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $v)), fn ($x) => $x !== ''));
    }
}
