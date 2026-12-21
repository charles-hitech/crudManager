<?php

namespace Modules\Dashboard\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\CompanyDB;

/**
 * Activity / error summary for one menu, for the Crud Manager Agent ("open Audit Log" / "any errors today?").
 * Menus without a scope here (Settings, Users, Roles, ...) only return their description.
 */
class MenuSummary
{
    /**
     * menu_key => ['categories' => activity_log categories (null = all)].
     *
     * @var array<string, array{categories?: list<string>|null}>
     */
    private const MAP = [
        'dashboard' => ['categories' => null],
        'analytics' => ['categories' => null],
        'logs' => ['categories' => null],
    ];

    public function __construct(private string $mode)
    {
    }

    public static function hasScope(string $key): bool
    {
        return isset(self::MAP[$key]);
    }

    /** @return array<string, mixed>|null null when the menu does not exist or is switched off */
    public function summarize(string $key, string $range, Carbon $from, Carbon $to): ?array
    {
        $item = DB::table('menu_items')->where('menu_key', $key)->where('is_active', 1)->whereNull('deleted_at')->first(['menu_key', 'label', 'section', 'route', 'description']);
        if (! $item) {
            return null;
        }

        $out = [
            'menu' => ['key' => $item->menu_key, 'label' => $item->label, 'section' => $item->section, 'route' => $item->route, 'description' => (string) $item->description],
            'mode' => $this->mode,
            'filter' => AnalyticsQuery::filter('activity', $range, $from, $to),
            'activity' => null,
        ];
        $scope = self::MAP[$key] ?? null;
        if (! $scope) {
            return $out;
        }

        $out['activity'] = $this->activity($scope, $range, $from, $to);

        return $out;
    }

    private function activity(array $scope, string $range, Carbon $from, Carbon $to): array
    {
        $q = new AnalyticsQuery;
        $categories = $scope['categories'] ?? null;
        [$pFrom, $pTo] = AnalyticsQuery::previousFor($range, $from, $to);

        $now = $q->scope($from, $to);
        $prev = $q->scope($pFrom, $pTo);
        $last = CompanyDB::table('activity_log');
        if ($categories) {
            $now->whereIn('category', $categories);
            $prev->whereIn('category', $categories);
            $last->whereIn('category', $categories);
        }

        return [
            'now' => AnalyticsQuery::summaryOf($now),
            'previous' => AnalyticsQuery::summaryOf($prev),
            'lastActivityAt' => $last->max('created_at'),
            'topFailures' => AnalyticsQuery::failuresOf($now, 3),
            'recentFailures' => AnalyticsQuery::recentFailuresOf($now, 5),
        ];
    }
}
