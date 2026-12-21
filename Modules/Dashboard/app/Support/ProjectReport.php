<?php

namespace Modules\Dashboard\Support;

use App\Models\User;
use App\Support\CronJobs;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Support\CompanyDB;

/**
 * Whole-project, daily and company-wise summaries for the Crud Manager Agent. Built on AnalyticsQuery so the
 * numbers match the Analytics Report; every part that can fail (cron) degrades to "unknown".
 */
class ProjectReport
{
    public function __construct(private string $mode)
    {
    }

    /** Company overview for the current company: activity health, cron problems. Cached 30 s. */
    public function overview(?User $user, ?array $period = null): array
    {
        $key = 'voice.overview.'.(CompanyDB::id() ?? 0).'.'.($user?->id ?? 0).'.'.$this->mode.($period ? '.'.md5($period[0].$period[1]->timestamp.$period[2]->timestamp) : '');

        return Cache::remember($key, 30, fn () => $this->buildOverview($period));
    }

    /** @param  array{0: string, 1: Carbon, 2: Carbon}|null  $period  [range, from, to] chosen in the agent filter; null = the usual today / yesterday / 7 days */
    private function buildOverview(?array $period = null): array
    {
        $q = new AnalyticsQuery;
        $now = now();
        $today = $q->summary($now->copy()->startOfDay(), $now);
        $yesterday = $q->summary($now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay());
        $week = $q->summary($now->copy()->subDays(6)->startOfDay(), $now);
        $topError = $q->topErrors($now->copy()->startOfDay(), $now, 1, true)[0] ?? null;

        $selected = null;
        if ($period) {
            [$range, $from, $to] = $period;
            [$pFrom, $pTo] = AnalyticsQuery::previousFor($range, $from, $to);
            $selected = [
                'now' => $q->summary($from, $to),
                'previous' => $q->summary($pFrom, $pTo),
                'filter' => AnalyticsQuery::filter('activity', $range, $from, $to),
            ];
        }

        return [
            'company' => app(CurrentCompany::class)->current()?->name,
            'mode' => $this->mode,
            'selected' => $selected,
            'today' => $today,
            'yesterday' => $yesterday,
            'week' => $week,
            'topError' => $topError,
            'lastActivityAt' => $q->lastActivityAt(),
            'cron' => $this->cron(),
        ];
    }
    private function cron(): array
    {
        try {
            return CronJobs::errorSummary();
        } catch (\Throwable) {
            return ['count' => 0, 'jobs' => []];
        }
    }

    /** A period (default today so far) against the period before it, with category breakdown and the main errors. */
    public function daily(string $module, string $range, Carbon $from, Carbon $to): array
    {
        $q = new AnalyticsQuery;
        [$pFrom, $pTo] = AnalyticsQuery::previousFor($range, $from, $to);
        $trend = $q->trend($from, $to);

        return [
            'date' => $from->isSameDay($to) ? $from->format('D j M Y') : $from->format('j M').' - '.$to->format('j M Y'),
            'filter' => AnalyticsQuery::filter($module, $range, $from, $to),
            'now' => $q->summary($from, $to),
            'previous' => $q->summary($pFrom, $pTo),
            'categories' => array_slice($q->categories($from, $to), 0, 8),
            'mode' => $this->mode,
            'topErrors' => $q->topErrors($from, $to, 3, true),
            'busiest' => $trend['busiest'],
            'lastActivityAt' => $q->lastActivityAt(),
        ];
    }
    /**
     * One row per company the user may use (all active companies for a super admin), each run as that company.
     *
     * @return array{rows: list<array>, totals: array, all_companies: bool}
     */
    public function companies(User $user, Carbon $from, Carbon $to, string $module = 'activity', int $limit = 25): array
    {
        $current = app(CurrentCompany::class);
        $rows = [];
        $allowed = $current->allowed($user);
        foreach ($allowed->take($limit) as $company) {
            try {
                $rows[] = $current->runAs((int) $company->id, function () use ($company, $from, $to) {
                    $q = new AnalyticsQuery;

                    return [
                        'id' => $company->id, 'name' => $company->name,
                        'all' => $q->summary($from, $to),
                        'lastActivityAt' => $q->lastActivityAt(),
                    ];
                });
            } catch (\Throwable) {
                $rows[] = ['id' => $company->id, 'name' => $company->name, 'all' => AnalyticsQuery::counts(null), 'lastActivityAt' => null, 'error' => true];
            }
        }

        usort($rows, fn ($a, $b) => [$b['all']['error'], $b['all']['total']] <=> [$a['all']['error'], $a['all']['total']]);

        $totals = AnalyticsQuery::counts(null);
        foreach ($rows as $r) {
            foreach ($totals as $k => $_) {
                $totals[$k] += $r['all'][$k];
            }
        }

        return ['rows' => $rows, 'totals' => $totals, 'all_companies' => (bool) $user->seesAllCompanies(), 'listed' => count($rows), 'more' => max(0, $allowed->count() - count($rows))];
    }
}
