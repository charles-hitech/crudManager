<?php

namespace Modules\Dashboard\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\CronJobs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Services\ActivityLogger;
use Modules\Core\Services\ModeManager;
use Modules\Core\Support\CompanyDB;
use Modules\Dashboard\Support\AdminReport;
use Modules\Dashboard\Support\AgentGuide;
use Modules\Dashboard\Support\AiAssistant;
use Modules\Dashboard\Support\AnalyticsQuery;
use Modules\Dashboard\Support\MenuSummary;
use Modules\Dashboard\Support\ProjectReport;
use Modules\MenuManagement\Services\MenuAccessService;
use Modules\Settings\Models\AppSetting;

/**
 * Data the Crud Manager Agent (footer widget, resources/js/Components/VoiceAgent.vue) reads out.
 * Routes already check login, the menu permission of the matching page and a 60 requests / minute throttle.
 * Here: the agent must be switched on for the company, results are cached for a short time per company + user + filter,
 * error texts are masked, and every report names the mode (demo / live) it was built from.
 */
class VoiceController extends Controller
{
    /** Seconds a finished report is reused (the same filter clicked again, several tabs, repeated questions). */
    private const CACHE_TTL = 45;

    /** Most companies one company-wise report lists; the rest is only counted. */
    private const COMPANY_LIMIT = 25;

    /** Most rows a cron report lists per list (the rest is only counted). */
    private const LIST_LIMIT = 25;

    private function enabled(): void
    {
        abort_unless(AppSetting::voiceAgentEnabled(), 404);
    }

    /** One cache entry per company, user, mode, report and filter. */
    private function cached(Request $request, string $kind, string $mode, \Closure $build): array
    {
        $params = $request->query();
        ksort($params);
        $key = sprintf('voice.%s.%d.%d.%s.%s', $kind, CompanyDB::id() ?? 0, (int) $request->user()?->id, $mode, md5(json_encode($params)));

        return Cache::remember($key, self::CACHE_TTL, $build);
    }

    /**
     * A question the agent could not match, answered by the AI the company chose in Settings (off unless a super admin set it up).
     * Always HTTP 200 with ok=false + a short reason on failure, so the agent can fall back to its normal reply.
     */
    public function ask(Request $request)
    {
        $this->enabled();
        $data = $request->validate([
            'q' => ['required', 'string', 'max:'.AiAssistant::MAX_QUESTION],
            'history' => ['nullable', 'array', 'max:'.AiAssistant::MAX_TURNS],
            'history.*.role' => ['in:user,assistant'],
            'history.*.content' => ['nullable', 'string', 'max:'.AiAssistant::MAX_QUESTION],
            'lang' => ['nullable', 'string', 'max:5'], // an unknown code is not an error: the company's default language is used
        ]);

        return response()->json(AiAssistant::answer($request->user(), $data['q'], $data['history'] ?? [], $data['lang'] ?? null));
    }

    /** Today's activity outcome plus the most frequent errors, for the agent to read out. */
    public function status(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        $mode = $modeManager->getActiveMode();

        return response()->json($this->cached($request, 'status', $mode, function () use ($mode) {
            $from = now()->startOfDay();
            $to = now();
            $q = new AnalyticsQuery;
            $s = $q->summary($from, $to);

            return [
                'mode' => $mode,
                'total' => $s['total'], 'info' => $s['info'], 'warning' => $s['warning'], 'error' => $s['error'],
                'errors' => $q->topErrors($from, $to, 3, true),
                'lastActivityAt' => $q->lastActivityAt(),
            ];
        }));
    }

    /** Whole-project overview for the current company; a `range` (like the Analytics filter) adds a "selected period" block. */
    public function overview(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        $period = $request->query->has('range') ? AnalyticsQuery::window($request, 'today') : null;

        return response()->json((new ProjectReport($modeManager->getActiveMode()))->overview($request->user(), $period));
    }

    /** A period (default today) against the one before it, with category breakdown. Filters: range, from, to. */
    public function daily(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        $mode = $modeManager->getActiveMode();

        return response()->json($this->cached($request, 'daily', $mode, function () use ($request, $mode) {
            $module = 'activity';
            [$range, $from, $to] = AnalyticsQuery::window($request, 'today');

            return (new ProjectReport($mode))->daily($module, $range, $from, $to);
        }));
    }

    /** One row per company the user may use (at most 25 listed). Filters: range, from, to. */
    public function companies(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        $mode = $modeManager->getActiveMode();
        $module = 'activity';
        [$range, $from, $to] = AnalyticsQuery::window($request);

        $report = $this->cached($request, 'companies', $mode, fn () => (new ProjectReport($mode))->companies($request->user(), $from, $to, $module, self::COMPANY_LIMIT) + [
            'mode' => $mode,
            'range' => $range,
            'label' => AnalyticsQuery::label($range, $from, $to),
            'filter' => AnalyticsQuery::filter($module, $range, $from, $to),
        ]);

        // Reading several companies at once is worth a trace in the activity log (who, what period).
        if (($report['listed'] ?? 0) > 1) {
            try {
                app(ActivityLogger::class)->info('Crud Manager Agent company-wise report viewed ('.$report['label'].', '.$report['listed'].' companies)', 'agent', ['user_id' => $request->user()?->id]);
            } catch (\Throwable) {
                // a log failure must never break the report
            }
        }

        return response()->json($report);
    }

    /**
     * Activity / error summary of ONE menu (the agent reads it when a menu is opened or asked about).
     * Needs read access to that very menu (role + company menus), whatever the route group allows.
     */
    public function menu(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        $key = (string) $request->query('key');
        abort_unless(preg_match('/^[a-z0-9-]{1,60}$/', $key) === 1, 422);
        abort_unless(app(MenuAccessService::class)->canRead($request->user(), $key), 403);

        $mode = $modeManager->getActiveMode();
        [$range, $from, $to] = AnalyticsQuery::window($request, '24h');
        $summary = $this->cached($request, 'menu', $mode, fn () => (new MenuSummary($mode))->summarize($key, $range, $from, $to) ?? []);
        abort_if($summary === [], 404);

        return response()->json($summary);
    }

    /** Cron jobs the company can see: which run, which are off and why, plus jobs hidden by switches. Filter: state=active|off|all. */
    public function cron(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        $mode = $modeManager->getActiveMode();

        return response()->json($this->cached($request, 'cron', $mode, function () use ($mode) {
            $jobs = CronJobs::statusList();
            $active = array_values(array_filter($jobs, fn ($j) => $j['active']));
            $off = array_values(array_filter($jobs, fn ($j) => ! $j['active']));
            $hidden = CronJobs::hiddenList();
            $cut = fn (array $rows) => array_slice($rows, 0, self::LIST_LIMIT);

            return [
                'mode' => $mode,
                'total' => count($jobs),
                'active_count' => count($active), 'off_count' => count($off), 'hidden_count' => count($hidden),
                'active' => $cut(array_map(fn ($j) => ['label' => $j['label'], 'group' => $j['group'], 'schedule' => $j['schedule'], 'last_ago' => $j['last_ago'], 'last_ok' => $j['last_ok']], $active)),
                'off' => $cut(array_map(fn ($j) => ['label' => $j['label'], 'group' => $j['group'], 'reason' => $j['reason']], $off)),
                'hidden' => $cut($hidden),
                'failing' => array_values(array_map(fn ($j) => $j['label'], array_filter($jobs, fn ($j) => $j['errors'] > 0))),
            ];
        }));
    }

    /** Security scan summary (last scan, protections on). Super admin only, like the Security page. */
    public function security(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $mode = $modeManager->getActiveMode();

        return response()->json($this->cached($request, 'security', $mode, fn () => (new AdminReport())->security() + ['mode' => $mode]));
    }

    /** Database changes made from the UI in a period (default last 24 hours). Super admin only. Filters: range, from, to. */
    public function database(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $mode = $modeManager->getActiveMode();

        return response()->json($this->cached($request, 'database', $mode, function () use ($request, $mode) {
            [$range, $from, $to] = AnalyticsQuery::window($request, '24h');

            return (new AdminReport())->database($from, $to, AnalyticsQuery::label($range, $from, $to)) + ['mode' => $mode];
        }));
    }

    /** Column encryption / data protection summary. Super admin only. */
    public function protection(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $mode = $modeManager->getActiveMode();

        return response()->json($this->cached($request, 'protection', $mode, fn () => (new AdminReport())->protection() + ['mode' => $mode]));
    }

    /** Unauthorized actions, sign-in attacks and file / server findings in a period (default last 7 days). Super admin only. */
    public function attacks(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $mode = $modeManager->getActiveMode();

        return response()->json($this->cached($request, 'attacks', $mode, function () use ($request, $mode) {
            [$range, $from, $to] = AnalyticsQuery::window($request, '7d');

            return (new AdminReport())->attacks($from, $to, AnalyticsQuery::label($range, $from, $to)) + ['mode' => $mode];
        }));
    }

    /** System Monitor summary (server, disk, memory, database, scheduler, cron). Super admin only. */
    public function monitor(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $mode = $modeManager->getActiveMode();

        return response()->json($this->cached($request, 'monitor', $mode, fn () => (new AdminReport())->monitor() + ['mode' => $mode]));
    }

    /** How a setting or main process works (steps, where to change it) plus its current state. Filter: topic. */
    public function guide(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        abort_unless(app(MenuAccessService::class)->canRead($request->user(), 'settings'), 403);
        $mode = $modeManager->getActiveMode();
        $topic = $request->query('topic') ? AgentGuide::resolve((string) $request->query('topic')) : (AgentGuide::topicFor(mb_substr((string) $request->query('q'), 0, 120)) ?? 'security');

        // The cache key is the resolved topic (not the free text), so different phrasings share one entry.
        $request->query->replace(['topic' => $topic]);

        return response()->json($this->cached($request, 'guide', $mode, fn () => (new AgentGuide())->build($topic) + ['mode' => $mode]));
    }

    /** Analytics summary for the agent to speak: same numbers as the Analytics Report page. */
    public function analytics(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        $mode = $modeManager->getActiveMode();

        return response()->json($this->cached($request, 'analytics', $mode, function () use ($request, $mode) {
            $q = new AnalyticsQuery;
            $module = 'activity';
            [$range, $from, $to] = AnalyticsQuery::window($request);
            [$prevFrom, $prevTo] = AnalyticsQuery::previousFor($range, $from, $to);
            $trend = $q->trend($from, $to);

            return [
                'mode' => $mode,
                'module' => $module,
                'range' => $range,
                'label' => AnalyticsQuery::label($range, $from, $to),
                'filter' => AnalyticsQuery::filter($module, $range, $from, $to),
                'now' => $q->summary($from, $to),
                'previous' => $q->summary($prevFrom, $prevTo),
                'busiest' => $trend['busiest'],
                'topError' => $q->topErrors($from, $to, 1, true)[0] ?? null,
            ];
        }));
    }
}
