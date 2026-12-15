<?php

namespace Modules\Settings\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Company\Models\Company;
use Modules\Core\Tenancy\TenantManager;

/**
 * Read-only server / database / cron information for the super admin System Monitor page.
 * Nothing here changes data and nothing runs a shell on production: server numbers come from PHP built-ins and
 * /proc (Linux); the Windows PowerShell fallback is for local development only. Every block is wrapped so one
 * failure shows "unavailable" for that block instead of breaking the page.
 */
class SystemMonitor
{
    public const HEARTBEAT_KEY = 'scheduler_heartbeat';

    private const CACHE_TTL = 300; // seconds, heavy blocks (table sizes, folder sizes, cron)

    /** Product related tables (a subset of config/tenancy.php 'tables'). */
    public const PRODUCT_TABLES = [];

    /** Where the Linux process info lives. Only tests change it (to a fixture folder). */
    public static string $procRoot = '/proc';

    private static function proc(string $path): string
    {
        return self::$procRoot.'/'.$path;
    }

    // ---------------------------------------------------------------- live (polled every few seconds)

    /** CPU %, load average, memory. Cheap; the only block the page polls. */
    public static function live(): array
    {
        // Shared for 1 second: several viewers (or a 1-second refresh) never multiply the work on the server.
        return Cache::remember('system_monitor.live', 1, fn () => [
            'time' => now()->format('H:i:s'),
            'cpu' => self::guard(fn () => self::cpu()),
            'memory' => self::guard(fn () => self::memory()),
            'load' => self::guard(fn () => function_exists('sys_getloadavg') && ($l = sys_getloadavg()) ? array_map(fn ($v) => round($v, 2), $l) : null),
            'php_memory' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]);
    }

    private static function cpu(): ?array
    {
        if (is_readable(self::proc('stat'))) {
            // No sleeping: compare with the sample the previous poll left in the cache (CPU use since that poll).
            $now = self::procStat();
            if (! $now) {
                return null;
            }
            $prev = Cache::get('system_monitor.cpu_prev');
            Cache::put('system_monitor.cpu_prev', $now + ['t' => microtime(true)], 60);
            if (! $prev || microtime(true) - $prev['t'] > 15) {
                usleep(100000); // first reading only
                $prev = $now;
                $now = self::procStat();
            }
            if ($now && ($total = $now['total'] - $prev['total']) > 0) {
                return ['percent' => round(100 * (1 - ($now['idle'] - $prev['idle']) / $total), 1), 'cores' => self::cores()];
            }

            return null;
        }
        if ($w = self::windows()) {
            return ['percent' => $w['cpu'], 'cores' => (int) getenv('NUMBER_OF_PROCESSORS') ?: null];
        }

        return null;
    }

    /**
     * Windows (local development only): one PowerShell call for CPU + memory, cached 5 seconds. PowerShell is slow
     * (about a second), so it must never run on every poll.
     *
     * @return array{cpu: float, total: int, free: int}|null
     */
    private static function windows(): ?array
    {
        if (! self::devWindows()) {
            return null;
        }

        return Cache::remember('system_monitor.windows', 5, function () {
            $cmd = 'powershell -NoProfile -Command "$o=Get-CimInstance Win32_OperatingSystem; $c=(Get-CimInstance Win32_Processor | Measure-Object -Property LoadPercentage -Average).Average; Write-Output (([string]$c) + \' \' + $o.TotalVisibleMemorySize + \' \' + $o.FreePhysicalMemory)"';
            [$c, $t, $f] = array_pad(explode(' ', trim((string) shell_exec($cmd))), 3, null);

            return is_numeric($c) && is_numeric($t) && is_numeric($f) ? ['cpu' => (float) $c, 'total' => (int) $t, 'free' => (int) $f] : null;
        });
    }

    private static function procStat(): ?array
    {
        $line = strtok((string) @file_get_contents(self::proc('stat')), "\n");
        $p = preg_split('/\s+/', trim((string) $line));
        if (! $p || $p[0] !== 'cpu' || count($p) < 5) {
            return null;
        }
        $v = array_map('intval', array_slice($p, 1, 8));

        return ['total' => array_sum($v), 'idle' => $v[3] + ($v[4] ?? 0)];
    }

    private static function cores(): ?int
    {
        $n = preg_match_all('/^processor\s*:/m', (string) @file_get_contents(self::proc('cpuinfo')));

        return $n ?: null;
    }

    private static function memory(): ?array
    {
        if (is_readable(self::proc('meminfo'))) {
            $info = (string) file_get_contents(self::proc('meminfo'));
            $get = fn ($k) => preg_match('/^'.$k.':\s+(\d+)/m', $info, $m) ? (int) $m[1] * 1024 : null;
            $total = $get('MemTotal');
            $avail = $get('MemAvailable') ?? $get('MemFree');
            if ($total && $avail !== null) {
                $swapT = $get('SwapTotal');

                return self::mem($total, $total - $avail) + ['swap_total' => $swapT, 'swap_used' => $swapT ? $swapT - ($get('SwapFree') ?? 0) : null];
            }

            return null;
        }
        if ($w = self::windows()) {
            return self::mem($w['total'] * 1024, ($w['total'] - $w['free']) * 1024);
        }

        return null;
    }

    private static function mem(int $total, int $used): array
    {
        return ['total' => $total, 'used' => $used, 'percent' => $total ? round(100 * $used / $total, 1) : 0];
    }

    /** Windows shell fallback: local development only, never on production. */
    private static function devWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows' && ! app()->isProduction() && function_exists('shell_exec')
            && ! in_array('shell_exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true);
    }

    // ---------------------------------------------------------------- static blocks (loaded with the page)

    public static function all(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('system_monitor.heavy');
            Cache::forget('system_monitor.project_disk');
        }

        return [
            'server' => self::guard(fn () => self::server()),
            'disk' => self::guard(fn () => self::disk()),
            'scheduler' => self::guard(fn () => self::scheduler()),
            'mysql' => self::guard(fn () => self::mysqlStatus()),
            'project' => ['own' => self::guard(fn () => self::ownProcesses()), 'disk' => self::guard(fn () => self::projectDisk())],
            'databases' => Cache::remember('system_monitor.heavy', self::CACHE_TTL, fn () => self::guard(fn () => self::databases())),
            'cron' => self::guard(fn () => self::cron()),
            'generated_at' => now()->format('d M Y, H:i:s'),
        ];
    }

    // One block set per System Monitor page, so a page only pays for what it shows.

    public static function forSummary(bool $fresh = false): array
    {
        self::forget($fresh);
        $cron = self::guard(fn () => self::cron()) ?? [];

        return [
            'mysql' => self::guard(fn () => self::mysqlStatus()),
            'disk' => self::guard(fn () => ['project' => self::volume(base_path())]),
            'databases' => self::cachedDatabases(),
            'cron' => $cron,
            'cron_problems' => self::problems($cron),
            'generated_at' => now()->format('d M Y, H:i:s'),
        ];
    }

    /** This project's own processes and folder sizes: the slowest block, so the page loads it after it has rendered. */
    public static function project(): array
    {
        return ['own' => self::guard(fn () => self::ownProcesses()), 'disk' => self::guard(fn () => self::projectDisk())];
    }

    public static function forServer(bool $fresh = false): array
    {
        self::forget($fresh);

        return [
            'server' => self::guard(fn () => self::server()),
            'disk' => self::guard(fn () => self::disk()),
            'scheduler' => self::guard(fn () => self::scheduler()),
            'cron_problems' => self::problems(self::guard(fn () => self::cron()) ?? []),
            'generated_at' => now()->format('d M Y, H:i:s'),
        ];
    }

    public static function forDatabase(bool $fresh = false): array
    {
        self::forget($fresh);

        return [
            'databases' => self::cachedDatabases(),
            'cron_problems' => self::problems(self::guard(fn () => self::cron()) ?? []),
            'generated_at' => now()->format('d M Y, H:i:s'),
        ];
    }

    public static function forCron(): array
    {
        $cron = self::guard(fn () => self::cron()) ?? [];

        return ['cron' => $cron, 'cron_problems' => self::problems($cron), 'generated_at' => now()->format('d M Y, H:i:s')];
    }

    private static function forget(bool $fresh): void
    {
        if ($fresh) {
            Cache::forget('system_monitor.heavy');
            Cache::forget('system_monitor.project_disk');
        }
    }

    private static function cachedDatabases(): mixed
    {
        return Cache::remember('system_monitor.heavy', self::CACHE_TTL, fn () => self::guard(fn () => self::databases()));
    }

    private static function problems(array $cron): int
    {
        return count(array_filter($cron, fn ($j) => $j['errors'] > 0 || $j['overdue'] || ($j['enabled'] && $j['skipped'])));
    }

    private static function server(): array
    {
        $uptime = null;
        if (is_readable(self::proc('uptime'))) {
            $secs = (int) strtok((string) file_get_contents(self::proc('uptime')), ' ');
            $uptime = sprintf('%dd %dh %dm', intdiv($secs, 86400), intdiv($secs % 86400, 3600), intdiv($secs % 3600, 60));
        }

        return [
            'os' => PHP_OS_FAMILY.' ('.php_uname('r').')',
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'mysql' => self::guard(fn () => (string) DB::selectOne('select version() as v')->v),
            'environment' => app()->environment(),
            'timezone' => config('app.timezone'),
            'uptime' => $uptime,
            'php_memory_limit' => ini_get('memory_limit'),
        ];
    }

    private static function disk(): array
    {
        $vol = fn (string $path) => self::volume($path);

        $dirs = Cache::remember('system_monitor.dirs', self::CACHE_TTL, function () {
            $out = [];
            foreach (['storage/logs' => storage_path('logs'), 'storage/app' => storage_path('app'), 'storage/framework' => storage_path('framework')] as $label => $path) {
                $out[] = ['label' => $label, 'bytes' => self::dirSize($path)];
            }

            return $out;
        });

        return ['project' => $vol(base_path()), 'storage' => $vol(storage_path()), 'folders' => $dirs];
    }

    private static function volume(string $path): ?array
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        return $total ? ['path' => $path, 'total' => $total, 'free' => $free, 'used' => $total - $free, 'percent' => round(100 * ($total - $free) / $total, 1)] : null;
    }

    /** Folder size with a file cap so a huge folder cannot stall the page. */
    private static function dirSize(string $path, int $maxFiles = 20000): ?int
    {
        if (! is_dir($path)) {
            return null;
        }
        $size = 0;
        $n = 0;
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $f) {
                $size += $f->isFile() ? $f->getSize() : 0;
                if (++$n >= $maxFiles) {
                    return $size; // partial: at least this much
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return $size;
    }

    /** Heartbeat written every minute by routes/console.php: tells whether the server cron (schedule:run) is alive. */
    private static function scheduler(): array
    {
        $ts = Cache::get(self::HEARTBEAT_KEY);
        if (! $ts) {
            return ['status' => 'unknown', 'last' => null, 'ago' => null];
        }
        $at = Carbon::createFromTimestamp((int) $ts);

        return ['status' => $at->diffInSeconds(now()) <= 150 ? 'running' : 'stopped', 'last' => $at->format('d M Y, H:i:s'), 'ago' => $at->diffForHumans()];
    }

    // ---------------------------------------------------------------- diagnostics (php artisan monitor:check)

    /**
     * Runs every reader once and says why a metric is unavailable. Used by `php artisan monitor:check` on a new server
     * (CPU / process numbers need two samples, so those are taken one second apart).
     *
     * @return list<array{name: string, ok: bool, detail: string}>
     */
    public static function diagnose(): array
    {
        $out = [];
        $add = function (string $name, bool $ok, string $detail) use (&$out) {
            $out[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
        };
        $fmt = fn ($b) => $b === null ? '—' : round($b / 1048576, 1).' MB';

        $disabled = array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))));
        $blocked = array_values(array_intersect($disabled, ['scandir', 'file_get_contents', 'disk_free_space', 'disk_total_space', 'sys_getloadavg', 'fileowner', 'getmyuid']));
        $add('PHP', true, PHP_VERSION.' ('.PHP_SAPI.') on '.PHP_OS_FAMILY.', user id '.(function_exists('posix_geteuid') ? posix_geteuid() : getmyuid()));
        $add('open_basedir', ! ini_get('open_basedir'), ini_get('open_basedir') ?: 'not set (good)');
        $add('disable_functions', ! $blocked, $blocked ? 'blocks: '.implode(', ', $blocked) : 'nothing the monitor needs is blocked');

        foreach (['stat', 'meminfo', 'uptime', 'self/stat'] as $f) {
            $add('/proc/'.$f, is_readable(self::proc($f)), is_readable(self::proc($f)) ? 'readable' : 'not readable (CPU / memory / process numbers will say unavailable)');
        }

        self::guard(fn () => self::cpu()); // first samples: CPU and process numbers compare against these
        self::guard(fn () => self::ownProcesses());
        sleep(1);
        $cpu = self::guard(fn () => self::cpu());
        $add('CPU', $cpu !== null, $cpu ? $cpu['percent'].'% over '.($cpu['cores'] ?? '?').' cores   (compare: top -bn1 | head -4)' : 'unavailable');

        $mem = self::guard(fn () => self::memory());
        $add('Memory', $mem !== null, $mem ? $fmt($mem['used']).' of '.$fmt($mem['total']).' = '.$mem['percent'].'%   (compare: free -m)' : 'unavailable');

        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $add('Load average', (bool) $load, $load ? implode(' / ', array_map(fn ($v) => round($v, 2), $load)).'   (compare: uptime)' : 'unavailable on this OS');

        $own = self::guard(fn () => self::ownProcesses());
        $add('Project processes', $own !== null, $own
            ? $own['total_count'].' processes, '.$fmt($own['total_rss']).' memory, CPU '.($own['total_cpu'] ?? 'n/a').'%   (compare: ps -u $(whoami) -o rss= | awk \'{s+=$1} END {print s/1024" MB"}\')'
            : 'unavailable (needs Linux /proc)');
        if ($own) {
            foreach (array_slice($own['processes'], 0, 5) as $p) {
                $add('  '.$p['name'], true, $p['count'].' × , '.$fmt($p['rss']).', CPU '.($p['cpu'] ?? 'n/a').'%');
            }
        }

        $disk = self::guard(fn () => self::disk());
        $add('Disk', (bool) ($disk['project'] ?? null), ($disk['project'] ?? null) ? $disk['project']['percent'].'% used, '.$fmt($disk['project']['free']).' free   (compare: df -h .)' : 'unavailable');

        $my = self::guard(fn () => self::mysqlStatus());
        $add('MySQL status', $my !== null, $my ? $my['connections'].' of '.$my['max_connections'].' connections, buffer pool '.$my['buffer_pool_percent'].'%' : 'could not read SHOW STATUS');

        return $out;
    }

    // ---------------------------------------------------------------- this project's own usage (not the whole server)

    /**
     * Processes owned by the same server user as this site (php-fpm / apache workers, artisan jobs, ...): count, memory
     * and CPU per process name. On shared hosting that user is the account, so the numbers are the account's, not the
     * whole server's. Linux only (reads /proc); Windows and locked-down hosts get null.
     */
    private static function ownProcesses(): ?array
    {
        if (! is_readable(self::proc('self/stat'))) {
            return null;
        }
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        $now = [];
        foreach (@scandir(self::$procRoot) ?: [] as $pid) {
            if (! ctype_digit($pid) || @fileowner(self::proc($pid)) !== $uid) {
                continue;
            }
            $stat = @file_get_contents(self::proc("{$pid}/stat"));
            $statm = @file_get_contents(self::proc("{$pid}/statm"));
            if (! $stat || ! $statm || ($open = strpos($stat, '(')) === false || ($close = strrpos($stat, ')')) === false) {
                continue;
            }
            $f = explode(' ', substr($stat, $close + 2));
            $now[$pid] = [
                'name' => substr($stat, $open + 1, $close - $open - 1),
                'ticks' => (int) ($f[11] ?? 0) + (int) ($f[12] ?? 0), // utime + stime (clock ticks, 100 per second)
                'rss' => ((int) (explode(' ', $statm)[1] ?? 0)) * 4096,
            ];
        }

        // CPU = ticks used since the previous poll, only for processes present in both samples.
        $t = microtime(true);
        $prev = Cache::get('system_monitor.proc_prev');
        Cache::put('system_monitor.proc_prev', ['t' => $t, 'p' => array_map(fn ($x) => $x['ticks'], $now)], 60);
        $dt = $prev ? $t - $prev['t'] : 0;
        $hasCpu = $dt > 0.5 && $dt < 30;

        $groups = [];
        foreach ($now as $pid => $p) {
            $g = &$groups[$p['name']];
            $g ??= ['name' => $p['name'], 'count' => 0, 'rss' => 0, 'ticks' => 0];
            $g['count']++;
            $g['rss'] += $p['rss'];
            if ($hasCpu && isset($prev['p'][$pid])) {
                $g['ticks'] += max(0, $p['ticks'] - $prev['p'][$pid]);
            }
            unset($g);
        }

        $rows = collect($groups)->map(fn ($g) => [
            'name' => $g['name'], 'count' => $g['count'], 'rss' => $g['rss'],
            'cpu' => $hasCpu ? round($g['ticks'] / (100 * $dt) * 100, 1) : null, // % of one core
        ])->sortByDesc('rss')->values();

        return [
            'processes' => $rows->take(8)->all(),
            'total_count' => $rows->sum('count'), 'total_rss' => $rows->sum('rss'),
            'total_cpu' => $hasCpu ? round($rows->sum('cpu'), 1) : null,
        ];
    }

    /** Size of this project's folder, split by top-level folder. A full walk is slow, so cached for an hour (Refresh data rebuilds it). */
    private static function projectDisk(): array
    {
        return Cache::remember('system_monitor.project_disk', 3600, function () {
            $parts = [];
            foreach (@scandir(base_path()) ?: [] as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                $path = base_path($e);
                $size = is_dir($path) ? self::dirSize($path, 60000) : (@filesize($path) ?: 0);
                $parts[] = ['name' => $e.(is_dir($path) ? '/' : ''), 'bytes' => (int) $size];
            }
            usort($parts, fn ($a, $b) => $b['bytes'] <=> $a['bytes']);

            return ['total' => array_sum(array_column($parts, 'bytes')), 'parts' => array_slice($parts, 0, 8), 'measured' => now()->format('d M Y, H:i')];
        });
    }

    /** MySQL server load: SHOW STATUS / VARIABLES are read-only and need no special privilege. */
    private static function mysqlStatus(): array
    {
        $status = collect(DB::select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Uptime','Threads_connected','Threads_running','Questions','Slow_queries','Aborted_connects','Innodb_buffer_pool_bytes_data')"))
            ->pluck('Value', 'Variable_name');
        $vars = collect(DB::select("SHOW VARIABLES WHERE Variable_name IN ('max_connections','innodb_buffer_pool_size')"))->pluck('Value', 'Variable_name');
        $uptime = (int) ($status['Uptime'] ?? 0);
        $bpSize = (int) ($vars['innodb_buffer_pool_size'] ?? 0);
        $bpUsed = (int) ($status['Innodb_buffer_pool_bytes_data'] ?? 0);
        $maxConn = (int) ($vars['max_connections'] ?? 0);
        $conn = (int) ($status['Threads_connected'] ?? 0);

        return [
            'uptime' => $uptime ? sprintf('%dd %dh %dm', intdiv($uptime, 86400), intdiv($uptime % 86400, 3600), intdiv($uptime % 3600, 60)) : null,
            'connections' => $conn, 'max_connections' => $maxConn, 'connections_percent' => $maxConn ? round(100 * $conn / $maxConn, 1) : null,
            'running' => (int) ($status['Threads_running'] ?? 0),
            'queries' => (int) ($status['Questions'] ?? 0), 'qps' => $uptime ? round(((int) ($status['Questions'] ?? 0)) / $uptime, 1) : null,
            'slow_queries' => (int) ($status['Slow_queries'] ?? 0), 'aborted' => (int) ($status['Aborted_connects'] ?? 0),
            'buffer_pool_size' => $bpSize, 'buffer_pool_used' => $bpUsed, 'buffer_pool_percent' => $bpSize ? round(100 * $bpUsed / $bpSize, 1) : null,
        ];
    }

    /** Live MySQL process list (read-only). Without the PROCESS privilege MySQL only lists the app user's own threads. */
    public static function processes(): array
    {
        try {
            $rows = DB::select('SELECT /*+ MAX_EXECUTION_TIME(5000) */ ID, USER, HOST, DB, COMMAND, TIME, STATE, INFO FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() ORDER BY TIME DESC');
        } catch (\Throwable) {
            return ['rows' => [], 'total' => 0, 'active' => 0, 'sleeping' => 0, 'error' => 'Could not read the process list', 'time' => now()->format('H:i:s')];
        }

        $list = collect($rows)->map(fn ($r) => [
            'id' => (int) $r->ID, 'user' => $r->USER, 'host' => explode(':', (string) $r->HOST)[0], 'db' => $r->DB,
            'command' => $r->COMMAND, 'time' => (int) $r->TIME, 'state' => $r->STATE,
            'query' => $r->INFO !== null ? mb_substr((string) $r->INFO, 0, 1000) : null,
            'active' => $r->COMMAND !== 'Sleep',
            // The Kill button is only offered where ProcessKiller would accept it (the app's own MySQL user).
            'killable' => ProcessKiller::appUser() !== '' && $r->USER === ProcessKiller::appUser(),
        ])->values();

        // Everything listed belongs to one MySQL user => the PROCESS privilege is most likely missing.
        $limited = $list->count() > 0 && $list->pluck('user')->unique()->count() === 1 && $list->first()['user'] === DB::connection()->getConfig('username');

        return [
            'rows' => $list->all(), 'total' => $list->count(), 'active' => $list->where('active', true)->count(),
            'sleeping' => $list->where('active', false)->count(), 'limited' => $limited, 'error' => null, 'time' => now()->format('H:i:s'),
        ];
    }

    // ---------------------------------------------------------------- databases (SELECT on information_schema only)

    private static function databases(): array
    {
        $dbs = [['name' => 'Central', 'database' => DB::getDatabaseName(), 'company' => null, 'tables' => null, 'error' => null]];
        $dbs[0] = array_merge($dbs[0], self::tableSizes(DB::connection()));

        if (TenantManager::enabled()) {
            $base = config('database.connections.'.TenantManager::CONNECTION) ?? [];
            $companies = Company::withTrashed()->where('db_ready', true)->whereNotNull('db_name')->get();
            foreach ($companies as $c) {
                $row = ['name' => $c->name, 'database' => $c->db_name, 'company' => (int) $c->id, 'tables' => null, 'error' => null];
                try {
                    // Own connection name: the app's "tenant" connection may be in use for the current company, so never touch it.
                    config(['database.connections.system_monitor' => array_merge($base, array_filter([
                        'database' => $c->db_name, 'host' => $c->db_host, 'username' => $c->db_username, 'password' => $c->db_password,
                    ], fn ($v) => $v !== null && $v !== ''))]);
                    DB::purge('system_monitor');
                    $row = array_merge($row, self::tableSizes(DB::connection('system_monitor')));
                } catch (\Throwable $e) {
                    $row['error'] = 'Could not connect';
                } finally {
                    DB::purge('system_monitor');
                }
                $dbs[] = $row;
            }
        }

        return $dbs;
    }

    private static function tableSizes(Connection $conn): array
    {
        try {
            $rows = $conn->select(
                'SELECT /*+ MAX_EXECUTION_TIME(5000) */ TABLE_NAME AS tname, TABLE_ROWS AS row_count, DATA_LENGTH AS data_bytes, INDEX_LENGTH AS index_bytes '
                .'FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = \'BASE TABLE\'',
                [$conn->getDatabaseName()]
            );
        } catch (\Throwable) {
            return ['tables' => [], 'error' => 'Could not read table sizes', 'total' => 0, 'data' => 0, 'index' => 0, 'rows' => 0];
        }

        $tables = collect($rows)->map(fn ($r) => [
            'name' => $r->tname, 'rows' => (int) $r->row_count, 'data' => (int) $r->data_bytes, 'index' => (int) $r->index_bytes,
            'total' => (int) $r->data_bytes + (int) $r->index_bytes, 'product' => in_array($r->tname, self::PRODUCT_TABLES, true),
        ])->sortByDesc('total')->values()->all();

        return [
            'tables' => $tables, 'error' => null,
            'total' => array_sum(array_column($tables, 'total')), 'data' => array_sum(array_column($tables, 'data')),
            'index' => array_sum(array_column($tables, 'index')), 'rows' => array_sum(array_column($tables, 'rows')),
        ];
    }

    // ---------------------------------------------------------------- cron (read straight from app_settings, no company switching)

    private static function cron(): array
    {
        $companies = DB::table('companies')->whereNull('deleted_at')->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $settings = DB::table('app_settings')->whereNull('deleted_at')->whereIn('company_id', $companies->pluck('id'))
            ->where(fn ($q) => $q->where('setting_key', 'like', 'cron\_%')) // escaped underscore: literal "cron_"
            ->get(['company_id', 'setting_key', 'setting_value'])->groupBy('company_id');

        $builtIn = config('cron_jobs.jobs', []);
        $result = [];
        foreach ($companies as $co) {
            $kv = ($settings[$co->id] ?? collect())->pluck('setting_value', 'setting_key');
            $custom = json_decode((string) ($kv['cron_custom_jobs'] ?? '[]'), true);
            $jobs = array_merge($builtIn, array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'group' => $c['group'] ?? 'Custom', 'minutes' => 15],
                is_array($custom) ? array_filter($custom, fn ($c) => isset($c['key'], $c['label'])) : []));

            foreach ($jobs as $job) {
                $k = $job['key'];
                $last = json_decode((string) ($kv["cron_{$k}_last"] ?? ''), true);
                $at = is_array($last) && ! empty($last['at']) ? Carbon::parse($last['at'])->setTimezone(config('app.timezone')) : null;
                $enabled = ($kv["cron_{$k}_enabled"] ?? '0') === '1';
                $errors = (int) ($kv["cron_{$k}_error_count"] ?? 0);
                $seconds = (int) ($kv["cron_{$k}_seconds"] ?? 0);
                $expr = trim((string) ($kv["cron_{$k}_expr"] ?? ''));
                $minutes = (int) ($kv["cron_{$k}_minutes"] ?? $job['minutes']) ?: (int) $job['minutes'];

                // Overdue: enabled, but nothing ran for more than 3x its interval (minute-based jobs only).
                $overdue = $enabled && ! $seconds && $expr === '' && $at && $at->diffInMinutes(now()) > max(5, $minutes * 3);

                $result[] = [
                    'company' => $co->name, 'group' => $job['group'] ?? '', 'key' => $k, 'label' => $job['label'], 'enabled' => $enabled,
                    'schedule' => $seconds ? "Every {$seconds} sec" : ($expr !== '' ? "Cron: {$expr}" : ($minutes < 60 ? "Every {$minutes} min" : ($minutes === 60 ? 'Every hour' : ($minutes < 1440 ? 'Every '.($minutes / 60).' hours' : 'Daily')))),
                    'last_ts' => $at?->timestamp, 'last_at' => $at?->format('d M Y, H:i:s'), 'ago' => $at?->diffForHumans(), 'last_ok' => is_array($last) ? (bool) ($last['ok'] ?? false) : null, 'skipped' => is_array($last) && ! empty($last['skipped']), 'note' => is_array($last) ? ($last['note'] ?? null) : null,
                    'seconds' => is_array($last) ? (float) ($last['seconds'] ?? 0) : null, 'via' => is_array($last) ? ($last['via'] ?? null) : null,
                    'errors' => $errors, 'overdue' => (bool) $overdue,
                    'product' => (bool) preg_match('/product|recipe/i', $k),
                ];
            }
        }

        // Jobs that have run come first (newest run first); never-run jobs follow in company / group order (stable sort).
        usort($result, fn ($a, $b) => ($b['last_ts'] ?? 0) <=> ($a['last_ts'] ?? 0));

        return $result;
    }

    private static function guard(\Closure $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable) {
            return null;
        }
    }
}
