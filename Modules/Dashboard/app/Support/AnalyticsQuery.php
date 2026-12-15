<?php

namespace Modules\Dashboard\Support;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Modules\Core\Support\CompanyDB;

/**
 * Numbers behind the Analytics Report, its CSV export and the Voice agent, so all three always agree.
 * Everything comes from sync_log for one mode, a time window and (optionally) one module:
 * ERPLY = direction erply_pull / erply_push, Shopify = shopify_push / shopify_pull.
 */
class AnalyticsQuery
{
    /** Preset key => length in minutes. */
    public const PRESETS = ['30m' => 30, '1h' => 60, '6h' => 360, '12h' => 720, '24h' => 1440, '7d' => 10080, '14d' => 20160, '30d' => 43200];

    public const MODULES = ['all', 'data'];

    public const FLOWS = ['erply_pull' => 'ERPLY pull', 'erply_push' => 'ERPLY push', 'shopify_push' => 'Shopify push', 'shopify_pull' => 'Shopify pull'];

    private const SUM = "COUNT(*) as total, SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) as success, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending, SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) as skipped, SUM(CASE WHEN retry_count > 0 THEN 1 ELSE 0 END) as retried";

    public function __construct(private string $mode)
    {
    }

    public static function module(?string $value): string
    {
        return in_array($value, self::MODULES, true) ? $value : 'all';
    }

    /**
     * @param  string  $default  range used when the request has none ("24h" for the Analytics page, "today" for the agent's daily summary)
     * @return array{0: string, 1: Carbon, 2: Carbon} range key, start, end
     */
    public static function window(Request $request, string $default = '24h'): array
    {
        $range = (string) $request->query('range', $default);

        if ($range === 'today') {
            return ['today', now()->startOfDay(), now()];
        }
        if ($range === 'yesterday') {
            return ['yesterday', now()->subDay()->startOfDay(), now()->subDay()->endOfDay()];
        }

        if ($range === 'custom') {
            try {
                $fromRaw = (string) $request->query('from');
                $toRaw = (string) $request->query('to');
                $from = Carbon::parse($fromRaw);
                $to = Carbon::parse($toRaw);
                // A date without a time ("2026-11-15") covers the whole day.
                $dateOnly = fn (string $v) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($v));
                $from = $dateOnly($fromRaw) ? $from->startOfDay() : $from->startOfMinute();
                $to = $dateOnly($toRaw) ? $to->endOfDay() : $to->endOfMinute();
                if ($from->lte($to) && $from->diffInDays($to) <= 366) {
                    return ['custom', $from, $to];
                }
            } catch (\Throwable) {
                // fall through to the default window
            }
            if (in_array($default, ['today', 'yesterday'], true)) {
                return self::window(new Request(['range' => $default]), $default);
            }
            $range = $default;
        }

        $range = isset(self::PRESETS[$range]) ? $range : '24h';

        return [$range, now()->subMinutes(self::PRESETS[$range]), now()];
    }

    /** Human label for a window, e.g. "last 24 hours". */
    public static function label(string $range, Carbon $from, Carbon $to): string
    {
        $names = ['today' => 'today', 'yesterday' => 'yesterday', '30m' => 'last 30 minutes', '1h' => 'last hour', '6h' => 'last 6 hours', '12h' => 'last 12 hours', '24h' => 'last 24 hours', '7d' => 'last 7 days', '14d' => 'last 14 days', '30d' => 'last 30 days'];
        if (isset($names[$range])) {
            return $names[$range];
        }

        return $from->isSameDay($to) ? 'the day of '.$from->format('j M') : 'the period from '.$from->format('j M').' to '.$to->format('j M');
    }

    /** The window to compare with: today / yesterday against the day before at the same time, others against the window just before. @return array{0: Carbon, 1: Carbon} */
    public static function previousFor(string $range, Carbon $from, Carbon $to): array
    {
        if (in_array($range, ['today', 'yesterday'], true)) {
            return [$from->copy()->subDay(), $to->copy()->subDay()];
        }

        return self::previous($from, $to);
    }

    /** What the agent's filter bar needs to show (and edit) for the window used. */
    public static function filter(string $module, string $range, Carbon $from, Carbon $to): array
    {
        return ['module' => $module, 'range' => $range, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'label' => self::label($range, $from, $to)];
    }
    public function scope(string $module, Carbon $from, Carbon $to)
    {
        $q = CompanyDB::table('sync_log')->where('mode', $this->mode)->whereBetween('synced_at', [$from, $to]);
        if (! in_array($module, ['all', 'data'], true)) {
            $q->where('direction', 'like', $module.'%');
        }

        return $q;
    }

    /** sync_log rows of the given entity types (and direction prefix, e.g. "erply" / "shopify") in a window; used for per-menu summaries. */
    public function scopeEntities(Carbon $from, Carbon $to, ?array $entities, ?string $direction = null)
    {
        $q = $this->scope('all', $from, $to);
        if ($entities) {
            $q->whereIn('entity_type', $entities);
        }
        if ($direction) {
            $q->where('direction', 'like', $direction.'%');
        }

        return $q;
    }

    /** Status counts for any sync_log query built by scope() / scopeEntities(). */
    public static function summaryOf($query): array
    {
        return self::counts((clone $query)->selectRaw(self::SUM)->first());
    }

    /** Most frequent failure texts of such a query: masked, short, with up to 3 example record ids each. */
    public static function failuresOf($query, int $limit = 3): array
    {
        return (clone $query)->where('status', 'failed')->whereNotNull('error_message')
            ->selectRaw("entity_type, error_message, COUNT(*) as n, MAX(synced_at) as last_at, SUBSTRING_INDEX(GROUP_CONCAT(DISTINCT erply_entity_id SEPARATOR ','), ',', 3) as ids")
            ->groupBy('entity_type', 'error_message')->orderByDesc('n')->limit($limit)->get()
            ->map(fn ($r) => ['entity' => $r->entity_type, 'message' => self::clean($r->error_message, 140, true), 'count' => (int) $r->n, 'last_at' => $r->last_at, 'ids' => array_values(array_filter(explode(',', (string) $r->ids)))])->values()->all();
    }

    /** The newest failed rows of such a query (masked message, record id, retries). */
    public static function recentFailuresOf($query, int $limit = 5): array
    {
        return (clone $query)->where('status', 'failed')->orderByDesc('synced_at')->orderByDesc('id')->limit($limit)
            ->get(['entity_type', 'erply_entity_id', 'error_message', 'retry_count', 'synced_at'])
            ->map(fn ($r) => ['entity' => $r->entity_type, 'record' => $r->erply_entity_id, 'message' => self::clean($r->error_message, 140, true), 'retries' => (int) $r->retry_count, 'at' => $r->synced_at])->values()->all();
    }

    public static function counts($r): array
    {
        $n = fn ($k) => (int) ($r->$k ?? 0);

        return ['total' => $n('total'), 'success' => $n('success'), 'failed' => $n('failed'), 'pending' => $n('pending'), 'skipped' => $n('skipped'), 'retried' => $n('retried')];
    }

    public function summary(string $module, Carbon $from, Carbon $to): array
    {
        return self::counts($this->scope($module, $from, $to)->selectRaw(self::SUM)->first());
    }

    /** The window of the same length right before this one. @return array{0: Carbon, 1: Carbon} */
    public static function previous(Carbon $from, Carbon $to): array
    {
        $span = $from->diffInSeconds($to) + 1;

        return [$from->copy()->subSeconds($span), $from->copy()->subSecond()];
    }

    /** ERPLY / Shopify totals for the window, whatever module is selected (for the module tabs). */
    public function perModule(Carbon $from, Carbon $to): array
    {
        // One grouped query by direction, then added up per module (erply_* / shopify_*).
        $out = ['all' => self::counts(null), 'erply' => self::counts(null), 'shopify' => self::counts(null)];
        $rows = $this->scope('all', $from, $to)->selectRaw('direction, '.self::SUM)->groupBy('direction')->get();
        foreach ($rows as $r) {
            $c = self::counts($r);
            $module = str_starts_with((string) $r->direction, 'shopify') ? 'shopify' : (str_starts_with((string) $r->direction, 'erply') ? 'erply' : null);
            foreach ($c as $k => $v) {
                $out['all'][$k] += $v;
                if ($module) {
                    $out[$module][$k] += $v;
                }
            }
        }

        return $out;
    }

    public function flows(string $module, Carbon $from, Carbon $to): array
    {
        $rows = $this->scope($module, $from, $to)->selectRaw('direction, '.self::SUM)->groupBy('direction')->orderByDesc('total')->get();

        return $rows->map(fn ($r) => ['direction' => $r->direction, 'name' => self::FLOWS[$r->direction] ?? str_replace('_', ' ', (string) $r->direction)] + self::counts($r))->values()->all();
    }

    public function entities(string $module, Carbon $from, Carbon $to): array
    {
        return $this->scope($module, $from, $to)->selectRaw('entity_type, MAX(synced_at) as last_at, '.self::SUM)
            ->groupBy('entity_type')->orderByDesc('total')->get()
            ->map(fn ($r) => ['entity' => $r->entity_type, 'last_at' => $r->last_at] + self::counts($r))->values()->all();
    }

    /** One short line of error text; with $mask emails and long numbers (ids, phone numbers) are hidden for the agent. */
    public static function clean(?string $text, int $max = 200, bool $mask = false): string
    {
        $t = preg_replace('/\s+/', ' ', (string) $text);
        if ($mask) {
            $t = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/', '[email]', $t);
            $t = preg_replace('/\d{6,}/', '[number]', $t);
        }

        return mb_substr(trim($t), 0, $max);
    }

    public function topErrors(string $module, Carbon $from, Carbon $to, int $limit = 8, bool $mask = false): array
    {
        return $this->scope($module, $from, $to)->where('status', 'failed')->whereNotNull('error_message')
            ->selectRaw('entity_type, error_message, COUNT(*) as n, MAX(synced_at) as last_at')
            ->groupBy('entity_type', 'error_message')->orderByDesc('n')->limit($limit)->get()
            ->map(fn ($r) => ['entity' => $r->entity_type, 'message' => self::clean($r->error_message, $mask ? 140 : 200, $mask), 'count' => (int) $r->n, 'last_at' => $r->last_at])->values()->all();
    }
    public function recentFailures(string $module, Carbon $from, Carbon $to, int $limit = 10): array
    {
        return $this->scope($module, $from, $to)->where('status', 'failed')->orderByDesc('synced_at')->orderByDesc('id')->limit($limit)
            ->get(['id', 'direction', 'entity_type', 'erply_entity_id', 'error_message', 'retry_count', 'synced_at'])
            ->map(fn ($r) => [
                'id' => $r->id, 'direction' => $r->direction, 'entity' => $r->entity_type, 'entity_id' => $r->erply_entity_id,
                'message' => mb_substr((string) $r->error_message, 0, 240), 'retries' => (int) $r->retry_count, 'at' => $r->synced_at,
            ])->values()->all();
    }

    /** Success / failed bars: per hour when the window is up to 48 hours, per day otherwise. */
    public function trend(string $module, Carbon $from, Carbon $to): array
    {
        $hourly = $from->diffInHours($to) <= 48;
        $bucket = $hourly ? "DATE_FORMAT(synced_at, '%Y-%m-%d %H:00:00')" : 'DATE(synced_at)';
        $rows = $this->scope($module, $from, $to)->selectRaw("{$bucket} as b, ".self::SUM)->groupBy('b')->get()->keyBy('b');

        $points = [];
        $cursor = $hourly ? $from->copy()->startOfHour() : $from->copy()->startOfDay();
        $guard = 0;
        while ($cursor->lte($to) && $guard++ < 400) {
            $key = $hourly ? $cursor->format('Y-m-d H:00:00') : $cursor->toDateString();
            $points[] = [
                'label' => $hourly ? $cursor->format('H:i') : $cursor->format('j M'),
                'title' => $hourly ? $cursor->format('D j M, H:00') : $cursor->format('D j M'),
            ] + self::counts($rows->get($key));
            $hourly ? $cursor->addHour() : $cursor->addDay();
        }

        $busiest = collect($points)->sortByDesc('total')->first();

        return [
            'hourly' => $hourly,
            'points' => $points,
            'busiest' => ($busiest && $busiest['total'] > 0) ? ['title' => $busiest['title'], 'total' => $busiest['total']] : null,
            'average' => count($points) ? round(array_sum(array_column($points, 'total')) / count($points), 1) : 0,
        ];
    }

    public function lastSyncAt(): ?string
    {
        return CompanyDB::table('sync_log')->where('mode', $this->mode)->max('synced_at');
    }
}
