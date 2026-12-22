<?php

namespace Modules\Dashboard\Support;

use App\Support\ColumnCrypt;
use Carbon\Carbon;
use Modules\Core\Models\ActivityLog;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\SecurityStore;
use Modules\Settings\Services\SensitiveColumnScanner;
use Modules\Settings\Services\SystemMonitor;

/**
 * Short summaries of the Security scan and the System Monitor for the Crud Manager Agent (super admin only, checked in the
 * controller). Numbers, statuses and project-relative file names only: no code excerpts, error text, hosts, users, keys.
 */
class AdminReport
{
    /** Audit events that change or can break the database (the same list that raises the "Database changes" notification). */
    private const RISKY = ['table_drop', 'table_truncate', 'table_delete', 'table_rename', 'table_options', 'table_column_drop', 'table_column_change', 'rows_deleted', 'process_killed', 'process_kill_failed'];

    /**
     * Database work done from the UI (Database Manage, Data Studio, migrations, killing a process), read from the activity log
     * (categories migration / schema / database). Counts, who and when; messages are masked and cut.
     */
    public function database(Carbon $from, Carbon $to, string $label): array
    {
        $rows = ActivityLog::query()->whereIn('category', ['migration', 'schema', 'database'])->whereBetween('created_at', [$from, $to])
            ->orderByDesc('id')->limit(500)->get(['level', 'category', 'message', 'context', 'created_at']);

        $events = [];
        $users = [];
        $risky = 0;
        $failed = 0;
        $recent = [];
        foreach ($rows as $r) {
            $ctx = is_array($r->context) ? $r->context : [];
            $event = (string) ($ctx['event'] ?? $r->category);
            $events[$event] = ($events[$event] ?? 0) + 1;
            if ($u = (string) ($ctx['user'] ?? '')) {
                $users[$u] = ($users[$u] ?? 0) + 1;
            }
            $risky += in_array($event, self::RISKY, true) ? 1 : 0;
            $failed += ($r->level === 'error' || str_ends_with($event, '_failed')) ? 1 : 0;
            if (count($recent) < 5) {
                $recent[] = ['ago' => $r->created_at?->diffForHumans(), 'user' => (string) ($ctx['user'] ?? 'system'), 'what' => AnalyticsQuery::clean($r->message, 110, true), 'level' => $r->level, 'risky' => in_array($event, self::RISKY, true)];
            }
        }
        arsort($events);
        arsort($users);

        return [
            'label' => $label, 'total' => $rows->count(), 'capped' => $rows->count() >= 500, 'failed' => $failed, 'risky' => $risky,
            'by_event' => array_map(fn ($e, $n) => ['event' => ucfirst(str_replace('_', ' ', (string) $e)), 'count' => $n, 'risky' => in_array($e, self::RISKY, true)], array_slice(array_keys($events), 0, 6), array_slice(array_values($events), 0, 6)),
            'users' => array_map(fn ($u, $n) => ['user' => $u, 'count' => $n], array_slice(array_keys($users), 0, 3), array_slice(array_values($users), 0, 3)),
            'last' => $recent[0] ?? null,
            'recent' => $recent,
        ];
    }

    /** How often a security alert was raised (log entry + e-mail / push when set up) and when the last one was. Never throws. */
    private function alertHistory(): array
    {
        try {
            $rows = ActivityLog::query()->where('category', 'security')->where('created_at', '>=', now()->subDays(30))->orderByDesc('id')->limit(300)->get(['level', 'message', 'context', 'created_at']);
        } catch (\Throwable) {
            return [];
        }
        $raised = $rows->filter(fn ($r) => is_array($r->context) && ($r->context['event'] ?? '') === 'security_alert');
        $cleared = $rows->first(fn ($r) => str_contains((string) $r->message, 'cleared'));
        $last = $raised->first();

        return [
            'raised_7d' => $raised->filter(fn ($r) => $r->created_at >= now()->subDays(7))->count(),
            'raised_30d' => $raised->count(),
            'last_ago' => $last?->created_at?->diffForHumans(),
            'last_level' => $last?->level,
            'last_headline' => $last ? AnalyticsQuery::clean($last->message, 120, true) : null,
            'cleared_ago' => $cleared?->created_at?->diffForHumans(),
            // Whether an alert also goes out by e-mail (mail on and a developer address saved). The address itself is never returned.
            'email_on' => AppSetting::get('mail_enabled', '0') === '1' && filled(AppSetting::get('developer_email')),
        ];
    }

    /**
     * Column encryption: how many columns are stored encrypted and which sensitive-looking ones are still plain text.
     * Column NAMES only; no stored value is ever read or returned.
     */
    public function protection(): array
    {
        $registry = ColumnCrypt::registry();
        $enabled = AppSetting::dataProtectionEnabled();
        $out = [
            'enabled' => $enabled,
            'key_set' => (bool) config('app.key'),
            'encrypted_tables' => count($registry),
            'encrypted_columns' => array_sum(array_map('count', $registry)),
            'encrypted_list' => array_slice(array_merge(...array_map(fn ($t, $cols) => array_map(fn ($c) => $t.'.'.$c, $cols), array_keys($registry), array_values($registry)) ?: [[]]), 0, 6),
            'scanned' => false,
        ];
        if (! $enabled) {
            return $out;
        }
        try {
            $scan = SensitiveColumnScanner::scan();
        } catch (\Throwable) {
            return $out;
        }
        $exposed = array_values(array_filter($scan['items'], fn ($i) => $i['status'] === 'exposed'));

        return $out + [
            'scanned' => true,
            'high_exposed' => (int) $scan['high_exposed'],
            'medium_exposed' => (int) $scan['medium_exposed'],
            'checked' => count($scan['items']),
            'exposed' => array_map(fn ($i) => ['column' => $i['table'].'.'.$i['column'], 'kind' => (string) ($i['kind'] ?? ''), 'risk' => (string) $i['risk']], array_slice($exposed, 0, 5)),
        ];
    }

    /** What the activity log calls each kind of sign-in / unauthorized event, matched on the message start. */
    private const AUTH_KINDS = [
        'Login locked' => 'locked', 'Login refused: IP' => 'refused', 'Login refused: "' => 'ip_blocked', 'Two-factor locked' => 'twofa',
        'Wrong master password' => 'pin', 'Two-factor setup locked' => 'twofa', 'Login failed' => 'failed', 'Rate limit hit' => 'rate',
    ];

    /**
     * Unauthorized actions and attacks in a period: sign-in lockouts, blocked IPs, wrong 2FA codes / master PINs and unauthorized
     * sign-in reports (activity log, category auth), plus what the last file scan says about changed files, malicious code and
     * server settings. Counts, times and IPs only; no passwords, codes or file contents.
     */
    public function attacks(Carbon $from, Carbon $to, string $label): array
    {
        $counts = ['failed' => 0, 'locked' => 0, 'refused' => 0, 'ip_blocked' => 0, 'twofa' => 0, 'pin' => 0, 'unauthorized' => 0, 'rate' => 0];
        $last = [];
        $ips = [];
        $recent = [];
        $unknownIps = [];
        $unknownNames = [];
        $unknown = 0;
        try {
            $rows = ActivityLog::query()->where('category', 'auth')->whereIn('level', ['warning', 'error'])->whereBetween('created_at', [$from, $to])
                ->orderByDesc('id')->limit(500)->get(['level', 'message', 'created_at', 'ip_address']);
        } catch (\Throwable) {
            $rows = collect();
        }
        foreach ($rows as $r) {
            $kind = null;
            foreach (self::AUTH_KINDS as $prefix => $k) {
                if (str_starts_with((string) $r->message, $prefix)) {
                    $kind = $k;
                    break;
                }
            }
            if ($kind === null && str_contains((string) $r->message, 'unauthorized sign-in')) {
                $kind = 'unauthorized';
            }
            if ($kind === null) {
                continue;
            }
            $counts[$kind]++;
            if (str_starts_with((string) $r->message, 'Login failed: unknown user')) {
                // attackers that are not users of the system: count, IPs and the (masked) names they tried
                $unknown++;
                if ($r->ip_address) {
                    $unknownIps[$r->ip_address] = ($unknownIps[$r->ip_address] ?? 0) + 1;
                }
                if (preg_match('/unknown user "([^"]+)"/', (string) $r->message, $m)) {
                    $unknownNames[$m[1]] = true;
                }
            }
            $last[$kind] ??= $r->created_at?->diffForHumans();
            if ($r->ip_address) {
                $ips[$r->ip_address] = ($ips[$r->ip_address] ?? 0) + 1;
            }
            if (count($recent) < 5) {
                $recent[] = ['ago' => $r->created_at?->diffForHumans(), 'kind' => $kind, 'what' => AnalyticsQuery::clean($r->message, 110, true)];
            }
        }
        arsort($ips);
        arsort($unknownIps);

        // The last file scan: files (changed / injected code) and server settings, grouped by finding type.
        $scan = null;
        $last_scan = SecurityStore::last();
        if ($last_scan) {
            $types = [];
            foreach ($last_scan['findings'] ?? [] as $f) {
                $t = (string) ($f['type'] ?? 'other');
                $types[$t]['count'] = ($types[$t]['count'] ?? 0) + 1;
                $types[$t]['serious'] = ($types[$t]['serious'] ?? 0) + (in_array($f['severity'] ?? '', ['critical', 'high'], true) ? 1 : 0);
            }
            $scan = [
                'ago' => ! empty($last_scan['scanned_at']) ? Carbon::parse($last_scan['scanned_at'])->diffForHumans() : null,
                'status' => $last_scan['status'] ?? 'ok',
                'integrity_changed' => (int) ($last_scan['integrity_changed'] ?? 0),
                'types' => $types,
            ];
        }

        return [
            'label' => $label, 'total' => array_sum($counts), 'counts' => $counts, 'last' => $last,
            'top_ip' => $ips ? ['ip' => (string) array_key_first($ips), 'count' => (int) reset($ips)] : null,
            'recent' => $recent, 'scan' => $scan,
            'unknown' => ['count' => $unknown, 'ips' => count($unknownIps), 'top' => array_slice(array_map(fn ($ip, $c) => ['ip' => (string) $ip, 'count' => $c], array_keys($unknownIps), $unknownIps), 0, 5), 'names' => array_slice(array_keys($unknownNames), 0, 10)],
        ];
    }

    /** Last security scan result plus the protections that are switched on. */
    public function security(): array
    {
        $last = SecurityStore::last();
        $base = SecurityStore::baseline();
        $protect = [
            'data_protection' => AppSetting::dataProtectionEnabled(),
            'two_factor_allowed' => AppSetting::ruleOn('allow_two_factor'),
            'two_factor_required' => AppSetting::get('require_two_factor') === '1',
            'master_pin_allowed' => AppSetting::ruleOn('allow_master_pin'),
            'ip_restriction_allowed' => AppSetting::ruleOn('allow_ip_restriction'),
        ];
        $out = ['scanned' => $last !== null, 'alerts' => SecurityStore::alertCount(), 'baseline' => $base['state'], 'protect' => $protect, 'history' => $this->alertHistory()];
        if (! $last) {
            return $out;
        }

        $at = ! empty($last['scanned_at']) ? Carbon::parse($last['scanned_at']) : null;
        $top = [];
        foreach (array_slice($last['findings'] ?? [], 0, 3) as $f) {
            $top[] = ['severity' => $f['severity'] ?? '', 'type' => $f['type'] ?? '', 'rule' => str_replace('_', ' ', (string) ($f['rule'] ?? '')), 'path' => mb_substr((string) ($f['path'] ?? ''), 0, 90)];
        }

        return $out + [
            'status' => $last['status'] ?? 'ok',
            'ago' => $at?->diffForHumans(),
            'stale' => $at ? $at->diffInDays(now()) >= 7 : true,
            'counts' => $last['counts'] ?? [],
            'files' => (int) ($last['files'] ?? 0),
            'integrity_changed' => (int) ($last['integrity_changed'] ?? 0),
            'ignored' => (int) ($last['ignored'] ?? 0),
            'top' => $top,
        ];
    }

    /** Server, disk, memory, MySQL, scheduler and cron health in one glance, with an overall verdict. */
    public function monitor(): array
    {
        $guard = function (\Closure $fn) {
            try {
                return $fn();
            } catch (\Throwable) {
                return null;
            }
        };
        $summary = $guard(fn () => SystemMonitor::forSummary()) ?? [];
        $server = $guard(fn () => SystemMonitor::forServer()) ?? [];
        $live = $guard(fn () => SystemMonitor::live()) ?? [];

        $mysql = $summary['mysql'] ?? null;
        $cron = $summary['cron'] ?? [];
        $bad = array_values(array_filter($cron, fn ($j) => ($j['errors'] ?? 0) > 0 || ! empty($j['overdue'])));
        $out = [
            'uptime' => $server['server']['uptime'] ?? null,
            'cpu' => $live['cpu']['percent'] ?? null,
            'memory' => $live['memory']['percent'] ?? null,
            'disk' => $summary['disk']['project']['percent'] ?? ($server['disk']['project']['percent'] ?? null),
            'scheduler' => $server['scheduler']['status'] ?? 'unknown',
            'scheduler_ago' => $server['scheduler']['ago'] ?? null,
            'mysql' => $mysql ? [
                'connections' => $mysql['connections'] ?? null, 'max' => $mysql['max_connections'] ?? null, 'percent' => $mysql['connections_percent'] ?? null,
                'slow' => $mysql['slow_queries'] ?? null, 'aborted' => $mysql['aborted'] ?? null, 'qps' => $mysql['qps'] ?? null,
            ] : null,
            'cron_total' => count($cron),
            'cron_problems' => count($bad),
            'cron_names' => array_values(array_unique(array_map(fn ($j) => (string) $j['label'], array_slice($bad, 0, 12)))),
            'security_alerts' => SecurityStore::alertCount(),
        ];
        $out['verdict'] = $this->verdict($out);

        return $out;
    }

    /** ok | warn | bad, plus the reasons (short phrases the card and the voice can list). */
    private function verdict(array $m): array
    {
        $bad = [];
        $warn = [];
        $pct = fn ($v) => $v === null ? null : (float) $v;

        if ($m['scheduler'] === 'stopped') {
            $bad[] = 'the scheduler has stopped';
        } elseif ($m['scheduler'] === 'unknown') {
            $warn[] = 'no scheduler heartbeat yet';
        }
        foreach (['disk' => 'disk', 'memory' => 'memory', 'cpu' => 'CPU'] as $k => $name) {
            $v = $pct($m[$k]);
            if ($v !== null && $v >= 90) {
                $bad[] = "$name is at ".round($v).'%';
            } elseif ($v !== null && $v >= ($k === 'disk' ? 80 : 85)) {
                $warn[] = "$name is at ".round($v).'%';
            }
        }
        $conn = $pct($m['mysql']['percent'] ?? null);
        if ($conn !== null && $conn >= 90) {
            $bad[] = 'database connections are almost full';
        } elseif ($conn !== null && $conn >= 75) {
            $warn[] = 'database connections are high';
        }
        if ($m['cron_problems'] > 0) {
            $warn[] = $m['cron_problems'].' cron '.($m['cron_problems'] === 1 ? 'job needs' : 'jobs need').' attention';
        }
        if ($m['security_alerts'] > 0) {
            $bad[] = $m['security_alerts'].' security '.($m['security_alerts'] === 1 ? 'alert' : 'alerts');
        }

        return ['level' => $bad ? 'bad' : ($warn ? 'warn' : 'ok'), 'reasons' => array_merge($bad, $warn)];
    }
}
