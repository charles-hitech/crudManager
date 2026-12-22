<?php

namespace Modules\Dashboard\Support;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Modules\Core\Support\CompanyDB;

/**
 * Numbers behind the Analytics Report, its CSV export and the Voice agent, so all three always agree.
 * Everything comes from the activity log for one time window; level = info / warning / error (debug counts as info).
 */
class AnalyticsQuery
{
    /** Preset key => length in minutes. */
    public const PRESETS = ['30m' => 30, '1h' => 60, '6h' => 360, '12h' => 720, '24h' => 1440, '7d' => 10080, '14d' => 20160, '30d' => 43200];

    public const MODULES = ['activity', 'data'];

    private const SUM = "COUNT(*) as total, SUM(CASE WHEN level = 'error' THEN 0 WHEN level = 'warning' THEN 0 ELSE 1 END) as info, SUM(CASE WHEN level = 'warning' THEN 1 ELSE 0 END) as warning, SUM(CASE WHEN level = 'error' THEN 1 ELSE 0 END) as error";

    public static function module(?string $value): string
    {
        return in_array($value, self::MODULES, true) ? $value : 'activity';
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

    public function scope(Carbon $from, Carbon $to)
    {
        return CompanyDB::table('activity_log')->whereBetween('created_at', [$from, $to]);
    }

    /** Level counts for any activity_log query built by scope(). */
    public static function summaryOf($query): array
    {
        return self::counts((clone $query)->selectRaw(self::SUM)->first());
    }

    /** Most frequent error texts of such a query: masked, short. */
    public static function failuresOf($query, int $limit = 3): array
    {
        return (clone $query)->where('level', 'error')->whereNotNull('message')
            ->selectRaw('category, message, COUNT(*) as n, MAX(created_at) as last_at')
            ->groupBy('category', 'message')->orderByDesc('n')->limit($limit)->get()
            ->map(fn ($r) => ['category' => $r->category, 'message' => self::clean($r->message, 140, true), 'count' => (int) $r->n, 'last_at' => $r->last_at])->values()->all();
    }

    /** The newest error rows of such a query (masked message). */
    public static function recentFailuresOf($query, int $limit = 5): array
    {
        return (clone $query)->where('level', 'error')->orderByDesc('created_at')->orderByDesc('id')->limit($limit)
            ->get(['category', 'message', 'created_at'])
            ->map(fn ($r) => ['category' => $r->category, 'message' => self::clean($r->message, 140, true), 'at' => $r->created_at])->values()->all();
    }

    public static function counts($r): array
    {
        $n = fn ($k) => (int) ($r->$k ?? 0);

        return ['total' => $n('total'), 'info' => $n('info'), 'warning' => $n('warning'), 'error' => $n('error')];
    }

    public function summary(Carbon $from, Carbon $to): array
    {
        return self::counts($this->scope($from, $to)->selectRaw(self::SUM)->first());
    }

    /** The window of the same length right before this one. @return array{0: Carbon, 1: Carbon} */
    public static function previous(Carbon $from, Carbon $to): array
    {
        $span = $from->diffInSeconds($to) + 1;

        return [$from->copy()->subSeconds($span), $from->copy()->subSecond()];
    }

    /** Counts per category (Auth, Settings, ...) for the window. */
    public function categories(Carbon $from, Carbon $to): array
    {
        return $this->scope($from, $to)->selectRaw('category, MAX(created_at) as last_at, '.self::SUM)
            ->groupBy('category')->orderByDesc('total')->get()
            ->map(fn ($r) => ['category' => (string) $r->category, 'last_at' => $r->last_at] + self::counts($r))->values()->all();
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

    public function topErrors(Carbon $from, Carbon $to, int $limit = 8, bool $mask = false): array
    {
        return $this->scope($from, $to)->where('level', 'error')->whereNotNull('message')
            ->selectRaw('category, message, COUNT(*) as n, MAX(created_at) as last_at')
            ->groupBy('category', 'message')->orderByDesc('n')->limit($limit)->get()
            ->map(fn ($r) => ['category' => (string) $r->category, 'message' => self::clean($r->message, $mask ? 140 : 200, $mask), 'count' => (int) $r->n, 'last_at' => $r->last_at])->values()->all();
    }

    public function recentFailures(Carbon $from, Carbon $to, int $limit = 10): array
    {
        return $this->scope($from, $to)->where('level', 'error')->orderByDesc('created_at')->orderByDesc('id')->limit($limit)
            ->get(['id', 'category', 'message', 'created_at'])
            ->map(fn ($r) => ['id' => $r->id, 'category' => (string) $r->category, 'message' => mb_substr((string) $r->message, 0, 240), 'at' => $r->created_at])->values()->all();
    }

    /** Entries / error bars: per hour when the window is up to 48 hours, per day otherwise. */
    public function trend(Carbon $from, Carbon $to): array
    {
        $hourly = $from->diffInHours($to) <= 48;
        $bucket = $hourly ? "DATE_FORMAT(created_at, '%Y-%m-%d %H:00:00')" : 'DATE(created_at)';
        $rows = $this->scope($from, $to)->selectRaw("{$bucket} as b, ".self::SUM)->groupBy('b')->get()->keyBy('b');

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

    public function lastActivityAt(): ?string
    {
        return CompanyDB::table('activity_log')->max('created_at');
    }
}
