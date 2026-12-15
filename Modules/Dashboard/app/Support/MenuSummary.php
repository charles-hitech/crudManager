<?php

namespace Modules\Dashboard\Support;

use Illuminate\Support\Facades\DB;
use Modules\Core\Support\CompanyDB;
use Carbon\Carbon;

/**
 * Sync / failure summary for one menu, for the SyncCare Agent ("open Orders" / "any failures in Payments?").
 * Menus that are not about syncing (Settings, Users, Roles, ...) have no scope here and only return their description.
 * Entity names are the ones sync_log / sync_state really hold (see config/cron_jobs.php).
 */
class MenuSummary
{
    /**
     * menu_key => ['entities' => sync_log entity types (null = all), 'direction' => direction prefix]. Empty since the ERPLY / Shopify
     * menus were removed: no menu has a sync scope any more.
     *
     * @var array<string, array{entities?: list<string>|null, direction?: string, shopify?: string}>
     */
    private const MAP = [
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
            'filter' => AnalyticsQuery::filter('all', $range, $from, $to),
            'sync' => null,
            'shopify' => null,
        ];
        $scope = self::MAP[$key] ?? null;
        if (! $scope) {
            return $out;
        }

        if (array_key_exists('entities', $scope) || isset($scope['direction'])) {
            $out['sync'] = $this->sync($scope, $range, $from, $to);
        }

        return $out;
    }

    private function sync(array $scope, string $range, Carbon $from, Carbon $to): array
    {
        $q = new AnalyticsQuery($this->mode);
        $entities = $scope['entities'] ?? null;
        $direction = $scope['direction'] ?? null;
        [$pFrom, $pTo] = AnalyticsQuery::previousFor($range, $from, $to);

        $now = $q->scopeEntities($from, $to, $entities, $direction);
        $last = CompanyDB::table('sync_log')->where('mode', $this->mode);
        if ($entities) {
            $last->whereIn('entity_type', $entities);
        }
        if ($direction) {
            $last->where('direction', 'like', $direction.'%');
        }

        return [
            'now' => AnalyticsQuery::summaryOf($now),
            'previous' => AnalyticsQuery::summaryOf($q->scopeEntities($pFrom, $pTo, $entities, $direction)),
            'lastSyncAt' => $last->max('synced_at'),
            'topFailures' => AnalyticsQuery::failuresOf($now, 3),
            'recentFailures' => AnalyticsQuery::recentFailuresOf($now, 5),
        ];
    }
}