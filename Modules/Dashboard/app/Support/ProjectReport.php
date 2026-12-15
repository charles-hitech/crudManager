<?php

namespace Modules\Dashboard\Support;

use App\Models\User;
use App\Support\CronJobs;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Services\ModeManager;
use Modules\Core\Support\CompanyDB;

/**
 * Whole-project, daily and company-wise summaries for the SyncCare Agent. Built on AnalyticsQuery so the
 * numbers match the Analytics Report; every part that can fail (connections, cron, Shopify) degrades to "unknown".
 */
class ProjectReport
{
    public function __construct(private string $mode)
    {
    }

    /** Company overview for the current company: connections, sync health, Shopify push status, cron problems. Cached 30 s. */
    public function overview(?User $user, ?array $period = null): array
    {
        $key = 'voice.overview.'.(CompanyDB::id() ?? 0).'.'.($user?->id ?? 0).'.'.$this->mode.($period ? '.'.md5($period[0].$period[1]->timestamp.$period[2]->timestamp) : '');

        return Cache::remember($key, 30, fn () => $this->buildOverview($period));
    }

    /** @param  array{0: string, 1: Carbon, 2: Carbon}|null  $period  [range, from, to] chosen in the agent filter; null = the usual today / yesterday / 7 days */
    private function buildOverview(?array $period = null): array
    {
        $q = new AnalyticsQuery($this->mode);
        $now = now();
        $today = $q->summary('all', $now->copy()->startOfDay(), $now);
        $yesterday = $q->summary('all', $now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay());
        $week = $q->summary('all', $now->copy()->subDays(6)->startOfDay(), $now);
        $topError = $q->topErrors('all', $now->copy()->startOfDay(), $now, 1, true)[0] ?? null;

        $selected = null;
        if ($period) {
            [$range, $from, $to] = $period;
            [$pFrom, $pTo] = AnalyticsQuery::previousFor($range, $from, $to);
            $selected = [
                'now' => $q->summary('all', $from, $to),
                'previous' => $q->summary('all', $pFrom, $pTo),
                'filter' => AnalyticsQuery::filter('all', $range, $from, $to),
            ];
        }

        return [
            'company' => app(CurrentCompany::class)->current()?->name,
            'mode' => $this->mode,
            'selected' => $selected,
            'connections' => $this->connections(),
            'today' => $today,
            'yesterday' => $yesterday,
            'week' => $week,
            'topError' => $topError,
            'lastSyncAt' => $q->lastSyncAt(),
            'erplyPull' => $this->erplyPull(),
            'shopify' => $this->shopifyPush(),
            'cron' => $this->cron(),
        ];
    }

    /** @return array{erply: null, shopify: null} the ERPLY / Shopify integrations were removed: no company uses them */
    private function connections(): array
    {
        return ['erply' => null, 'shopify' => null];
    }

    /** Last ERPLY pull time per entity. */
    private function erplyPull(): array
    {
        try {
            return CompanyDB::table('sync_state')->where('mode', $this->mode)->orderBy('entity_type')->get(['entity_type', 'last_sync_at'])
                ->map(fn ($r) => ['entity' => $r->entity_type, 'last_sync_at' => $r->last_sync_at ? (string) $r->last_sync_at : null])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** Shopify push counts: always null (integration removed). */
    private function shopifyPush(): ?array
    {
        return null;
    }

    private function cron(): array
    {
        try {
            return CronJobs::errorSummary();
        } catch (\Throwable) {
            return ['count' => 0, 'jobs' => []];
        }
    }

    /** A period (default today so far) against the period before it, with module / entity breakdowns and the main errors. */
    public function daily(string $module, string $range, Carbon $from, Carbon $to): array
    {
        $q = new AnalyticsQuery($this->mode);
        [$pFrom, $pTo] = AnalyticsQuery::previousFor($range, $from, $to);
        $trend = $q->trend($module, $from, $to);

        return [
            'date' => $from->isSameDay($to) ? $from->format('D j M Y') : $from->format('j M').' - '.$to->format('j M Y'),
            'filter' => AnalyticsQuery::filter($module, $range, $from, $to),
            'now' => $q->summary($module, $from, $to),
            'previous' => $q->summary($module, $pFrom, $pTo),
            'modules' => $q->perModule($from, $to),
            'entities' => array_slice($q->entities($module, $from, $to), 0, 8),
            'mode' => $this->mode,
            'topErrors' => $q->topErrors($module, $from, $to, 3, true),
            'busiest' => $trend['busiest'],
            'lastSyncAt' => $q->lastSyncAt(),
        ];
    }
    /**
     * One row per company the user may use (all active companies for a super admin), each run as that company.
     *
     * @return array{rows: list<array>, totals: array, all_companies: bool}
     */
    public function companies(User $user, Carbon $from, Carbon $to, string $module = 'all', int $limit = 25): array
    {
        $current = app(CurrentCompany::class);
        $modes = app(ModeManager::class);
        $rows = [];
        $allowed = $current->allowed($user);
        foreach ($allowed->take($limit) as $company) {
            try {
                $rows[] = $current->runAs((int) $company->id, function () use ($company, $modes, $from, $to, $module) {
                    $q = new AnalyticsQuery($modes->getActiveMode());
                    $split = $q->perModule($from, $to);

                    return [
                        'id' => $company->id, 'name' => $company->name,
                        'all' => $split[$module], 'erply' => $split['erply'], 'shopify' => $split['shopify'], // "all" holds the chosen module's numbers
                        'lastSyncAt' => $q->lastSyncAt(),
                    ];
                });
            } catch (\Throwable) {
                $rows[] = ['id' => $company->id, 'name' => $company->name, 'all' => AnalyticsQuery::counts(null), 'erply' => AnalyticsQuery::counts(null), 'shopify' => AnalyticsQuery::counts(null), 'lastSyncAt' => null, 'error' => true];
            }
        }

        usort($rows, fn ($a, $b) => [$b['all']['failed'], $b['all']['total']] <=> [$a['all']['failed'], $a['all']['total']]);

        $totals = AnalyticsQuery::counts(null);
        foreach ($rows as $r) {
            foreach ($totals as $k => $_) {
                $totals[$k] += $r['all'][$k];
            }
        }

        return ['rows' => $rows, 'totals' => $totals, 'all_companies' => (bool) $user->seesAllCompanies(), 'listed' => count($rows), 'more' => max(0, $allowed->count() - count($rows))];
    }
}
