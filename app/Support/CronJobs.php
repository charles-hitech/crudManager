<?php

namespace App\Support;

use Cron\CronExpression;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Core\Services\ActivityLogger;
use Modules\Core\Services\ModeManager;
use Modules\Core\Support\CompanyDB;
use Modules\Settings\Models\AppSetting;

/**
 * UI-controlled cron schedule, read by routes/console.php.
 * Built-in jobs come from config/cron_jobs.php; custom jobs (added in the UI) are stored as JSON in
 * app_settings["cron_custom_jobs"]. Per job: enabled flag, interval in minutes, optional raw cron expression.
 */
class CronJobs
{
    private const CUSTOM = 'cron_custom_jobs';

    /** @return array<int, array> built-in + custom jobs */
    public static function jobs(): array
    {
        $custom = array_map(function ($c) {
            $isUrl = ($c['type'] ?? 'command') === 'url';
            $command = $c['command'] ?? null;

            return [
                'key' => $c['key'], 'group' => self::cleanGroup($c['group'] ?? null), 'label' => $c['label'], 'command' => $isUrl ? null : $command,
                'url' => $isUrl ? ($c['url'] ?? null) : null, 'type' => $isUrl ? 'url' : 'command', 'send_key' => ! empty($c['send_key']),
                'minutes' => 15, 'custom' => true,
            ];
        }, self::customDefs());

        return array_merge(config('cron_jobs.jobs', []), $custom);
    }

    /**
     * Jobs to LIST (Cron Jobs tab, Workflow, error bell). Original array keys are kept (nextRun() staggers by position in jobs()).
     * The scheduler and validation keep using jobs().
     *
     * @return array<int, array>
     */
    public static function visibleJobs(): array
    {
        return self::jobs();
    }

    /**
     * Built-in jobs that would do nothing right now, so they are neither listed nor run. None are defined any more.
     *
     * @return list<string>
     */
    public static function idleJobKeys(): array
    {
        return [];
    }

    /** Group (parent) a custom job is listed under; blank falls back to "Custom". */
    public static function cleanGroup(?string $group): string
    {
        $g = trim(preg_replace('/\s+/', ' ', (string) $group));

        return $g === '' ? 'Custom' : mb_substr($g, 0, 40);
    }

    /** Existing group names (built-in + custom) to suggest when adding / editing a job. */
    public static function groups(): array
    {
        return array_values(array_unique(array_map(fn ($j) => $j['group'], self::visibleJobs())));
    }

    /** @return array<int, array{key:string,label:string,command:string}> */
    public static function customDefs(): array
    {
        $raw = json_decode((string) AppSetting::get(self::CUSTOM, '[]'), true);

        return is_array($raw) ? array_values(array_filter($raw, fn ($c) => isset($c['key'], $c['label']) && (isset($c['command']) || isset($c['url'])))) : [];
    }

    public static function saveCustomDefs(array $defs): void
    {
        AppSetting::setMany([self::CUSTOM => json_encode(array_values($defs))]);
    }

    /** Artisan commands a job may run (whitelist: only the sync commands). */
    public static function allowedCommands(): array
    {
        return collect(config('cron_jobs.jobs', []))->mapWithKeys(fn ($j) => [$j['command'] => $j['label'].' ('.$j['group'].')'])->all();
    }

    /** Company that falls back to CRON_ACCESS_KEY from .env (the first/default company). */
    private static function envKeyCompanyId(): int
    {
        return (int) DB::table('companies')->whereNull('deleted_at')->orderBy('id')->value('id');
    }

    /** Current company's cron access key: UI-saved (encrypted) value first; the .env key only serves the default company. */
    public static function accessKey(): string
    {
        $own = AppSetting::getSecret('cron_access_key');
        if ($own) {
            return (string) $own;
        }

        return AppSetting::companyId() === self::envKeyCompanyId() ? (string) config('app.cron_access_key') : '';
    }

    public static function keySource(): string
    {
        if (AppSetting::getSecret('cron_access_key')) {
            return 'ui';
        }
        // A value is stored but cannot be decrypted (APP_KEY differs from the one that encrypted it).
        if (AppSetting::get('cron_access_key')) {
            return 'unreadable';
        }

        return (AppSetting::companyId() === self::envKeyCompanyId() && config('app.cron_access_key')) ? 'env' : 'none';
    }

    /** Which company a cron access key belongs to (each company has its own key), or null when it matches none. */
    public static function companyForKey(string $apiKey, ?int $companyId = null): ?int
    {
        if ($apiKey === '') {
            return null;
        }
        // Through the model (same connection as the writer; soft-deleted rows are ignored).
        $rows = AppSetting::query()->where('setting_key', 'cron_access_key')
            ->whereNotNull('company_id')->whereNotNull('setting_value')->get(['company_id', 'setting_value']);
        $hasOwn = [];
        foreach ($rows as $r) {
            try {
                $plain = Crypt::decryptString($r->setting_value);
            } catch (\Throwable) {
                continue;
            }
            $hasOwn[(int) $r->company_id] = true;
            // When the caller names a company, only that company's own key counts.
            if ($companyId !== null && (int) $r->company_id !== $companyId) {
                continue;
            }
            if ($plain !== '' && hash_equals($plain, $apiKey)) {
                return (int) $r->company_id;
            }
        }

        $env = (string) config('app.cron_access_key');
        $default = self::envKeyCompanyId();
        if ($env !== '' && $default && ($companyId === null || $companyId === $default) && ! isset($hasOwn[$default]) && hash_equals($env, $apiKey)) {
            return $default;
        }

        return null;
    }

    /** Case-insensitive name clash with any built-in or custom job (optionally ignoring one key). */
    public static function labelTaken(string $label, ?string $exceptKey = null): bool
    {
        $label = mb_strtolower(trim($label));
        foreach (self::jobs() as $j) {
            if ($j['key'] !== $exceptKey && mb_strtolower(trim($j['label'])) === $label) {
                return true;
            }
        }

        return false;
    }

    /** Scheduler action for a custom URL job: GET the URL (optionally with the cron access key header). */
    public static function callUrl(array $job): bool
    {
        try {
            $req = Http::timeout(120);
            if (! empty($job['send_key']) && ($k = self::accessKey()) !== '') {
                $req = $req->withHeaders(['X-ACCESS-Key' => $k]);
            }
            $res = $req->get($job['url']);
            app(ActivityLogger::class)->info('Cron URL job '.$job['label'].': HTTP '.$res->status(), 'cron');
            self::$urlErrors[$job['key']] = $res->successful() ? null : 'HTTP '.$res->status().' from '.$job['url'];

            return $res->successful(); // false -> the scheduler counts the run as failed
        } catch (\Throwable $e) {
            app(ActivityLogger::class)->error('Cron URL job '.$job['label'].' failed: '.$e->getMessage(), 'cron');
            self::$urlErrors[$job['key']] = $e->getMessage();

            return false;
        }
    }

    /** Consecutive failures after which the developer is emailed. */
    public const ALERT_AFTER = 3;

    /** @var array<string, float> start time per job key for the run in progress */
    private static array $started = [];

    /** @var array<string, string|null> last URL-job failure message per job key */
    private static array $urlErrors = [];

    public static function markStart(array $job): void
    {
        self::$started[$job['key']] = microtime(true);
        self::$urlErrors[$job['key']] = null;
        Realtime::cron($job['key'], 'running');
    }

    public static function markEnd(array $job, bool $ok): void
    {
        $seconds = isset(self::$started[$job['key']]) ? microtime(true) - self::$started[$job['key']] : 0.0;
        $startedAt = isset(self::$started[$job['key']]) ? Carbon::createFromTimestamp((int) self::$started[$job['key']]) : now()->subMinutes(5);
        unset(self::$started[$job['key']]);
        $error = $ok ? null : (self::$urlErrors[$job['key']] ?? self::latestCronError($startedAt, $job) ?? 'Job exited with a failure (no error detail was logged).');
        self::record($job["key"], $ok, $seconds, "scheduler", $error, $job, $ok ? self::latestCronNote($job, $startedAt) : null);
    }

    /**
     * Newest "error" activity-log line in the cron category since the job started, for THIS job's command only.
     * Jobs run side by side, so without the command filter one job showed another job's error (the Recipes job
     * displayed the Stock job's "No synced products found").
     */
    private static function latestCronError(Carbon $since, array $job = []): ?string
    {
        try {
            $q = CompanyDB::table('activity_log')->where('level', 'error')->where('category', 'cron')
                ->where('created_at', '>=', $since);
            if (! empty($job['command'])) {
                $q->where('context->command', $job['command']);
            }

            return $q->orderByDesc('id')->value('message');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * What the command said about this run, from the cron activity log: either the reason it skipped (nothing was
     * pulled) or its result line ("0 synced, 0 failed, 0 skipped"). Null for URL jobs or when nothing was logged.
     *
     * @return array{skipped: bool, note: string}|null
     */
    private static function latestCronNote(array $job, Carbon $startedAt): ?array
    {
        if (empty($job['command'])) {
            return null;
        }
        try {
            $row = CompanyDB::table('activity_log')->where('category', 'cron')->where('created_at', '>=', now()->subMinutes(10))
                ->where("context->command", $job["command"])->orderByDesc('id')->first(['message', 'context', 'created_at']);
            if (! $row) {
                return null;
            }
            $ctx = json_decode((string) $row->context, true);
            $skipped = is_array($ctx) && ! empty($ctx['skipped']);
            // A result line only counts when it belongs to this run; a skip reason stays valid while it keeps repeating.
            if (! $skipped && Carbon::parse($row->created_at)->lt($startedAt->copy()->subSeconds(2))) {
                return null;
            }

            return ['skipped' => $skipped, 'note' => $skipped ? (string) $ctx['skipped'] : (string) preg_replace('/^Cron \[[^\]]*\] \[[^\]]*\]: /', '', (string) $row->message)];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Save when a job last ran (date/time, result, duration, how it was triggered) in app_settings. Never throws. */
    public static function record(string $key, bool $ok, float $seconds, string $via, ?string $error = null, ?array $job = null, ?array $note = null): void
    {
        try {
            $wasFailing = (int) AppSetting::get("cron_{$key}_error_count", '0') > 0;
            $values = ["cron_{$key}_last" => json_encode([
                'at' => now()->toIso8601String(), 'ok' => $ok, 'seconds' => round($seconds, 1), 'via' => $via,
            ...($note ? ['skipped' => (bool) $note['skipped'], 'note' => mb_substr((string) $note['note'], 0, 300)] : []),
            ])];

            if ($ok) {
                $values["cron_{$key}_error_count"] = '0';
                $values["cron_{$key}_alerted"] = '0';
            } else {
                $count = (int) AppSetting::get("cron_{$key}_error_count", '0') + 1;
                $values["cron_{$key}_error_count"] = (string) $count;
                $values["cron_{$key}_last_error"] = json_encode([
                    'at' => now()->toIso8601String(), 'message' => mb_substr($error ?? 'Job failed.', 0, 2000),
                ]);
            }
            // Keep the newest run that actually did something: an empty incremental run (every 30 s) must not hide it.
            if ($note && ! $note['skipped'] && preg_match('/(\d+) synced, (\d+) failed/', (string) $note['note'], $m) && ((int) $m[1] > 0 || (int) $m[2] > 0)) {
                $values["cron_{$key}_last_data"] = json_encode(['at' => now()->toIso8601String(), 'note' => mb_substr((string) $note['note'], 0, 300)]);
            }
            AppSetting::setMany($values);
            Realtime::cron($key, $ok ? 'ok' : 'failed');
            Realtime::sync('', false); // a finished run has updated sync_state / counts

            if (! $ok && $job) {
                CronAlerts::maybeSend($job, (int) $values["cron_{$key}_error_count"], $error ?? 'Job failed.');
            }
            if ($job) {
                self::pushAlerts($job, $ok, $wasFailing, (int) ($values["cron_{$key}_error_count"] ?? 0), $error);
            }
        } catch (\Throwable) {
            // run history must never break a sync
        }
    }

    /**
     * Push notifications for a finished run (Settings > Notifications). Never throws.
     *  - cron_failed: once per failing streak, when the error count passes ALERT_AFTER (same moment as the developer email).
     *  - sync_result: any failed run (at most one per job per 15 minutes) and the first success after failures.
     */
    private static function pushAlerts(array $job, bool $ok, bool $wasFailing, int $count, ?string $error): void
    {
        try {
            $key = $job['key'];
            $label = (string) ($job['label'] ?? $key);
            $url = '/workflow?errors=1';
            $companyId = app(\Modules\Company\Services\CurrentCompany::class)->hasContext() ? app(\Modules\Company\Services\CurrentCompany::class)->id() : null;

            if ($ok) {
                if ($wasFailing) {
                    PushNotifier::notify('sync_result', $companyId, "Recovered: {$label}", 'The job ran successfully again.', $url);
                }
                AppSetting::setMany(["cron_{$key}_push_alerted" => '0']);

                return;
            }
            $msg = mb_substr((string) ($error ?? 'Job failed.'), 0, 160);
            if ($count > self::ALERT_AFTER && AppSetting::get("cron_{$key}_push_alerted", '0') !== '1') {
                PushNotifier::notify('cron_failed', $companyId, "Cron job failing: {$label}", "Failed {$count} times in a row. {$msg}", $url);
                AppSetting::setMany(["cron_{$key}_push_alerted" => '1']);
            }
            if (\Illuminate\Support\Facades\Cache::add("push.sync.{$key}", 1, 900)) {
                PushNotifier::notify('sync_result', $companyId, "Failed: {$label}", $msg, $url);
            }
        } catch (\Throwable) {
            // a push must never break a sync
        }
    }

    /** Last error of a job (kept as history after a later success), or null. */
    public static function lastError(array $job): ?array
    {
        $d = json_decode((string) AppSetting::get("cron_{$job['key']}_last_error", ''), true);
        if (! is_array($d) || empty($d['at'])) {
            return null;
        }
        $at = Carbon::parse($d['at'])->setTimezone(config('app.timezone'));

        return ['at' => $at->format('D, M jS Y, h:i A'), 'at_raw' => $at->format('Y-m-d H:i:s'), 'ago' => $at->diffForHumans(), 'message' => (string) ($d['message'] ?? '')];
    }

    public static function errorCount(array $job): int
    {
        return (int) AppSetting::get("cron_{$job['key']}_error_count", '0');
    }

    /** Jobs currently failing (error count > 0): total for the header bell. */
    public static function errorSummary(): array
    {
        $names = [];
        foreach (self::visibleJobs() as $j) {
            if (self::errorCount($j) > 0) {
                $names[] = $j['label'];
            }
        }

        return ['count' => count($names), 'jobs' => $names];
    }

    public static function resetErrors(string $key): void
    {
        AppSetting::setMany(["cron_{$key}_error_count" => '0', "cron_{$key}_alerted" => '0']);
    }

    /** URL-based cron: a hit on a built-in job's URL counts as that job's last run. */
    public static function markUrlHit(Request $request, bool $ok, float $seconds): void
    {
        try {
            $path = '/'.ltrim($request->path(), '/');
            foreach (self::jobs() as $job) {
                if (empty($job['url']) || ($job['type'] ?? '') === 'url') {
                    continue;
                }
                $p = parse_url($job['url']);
                if (($p['path'] ?? '') !== $path) {
                    continue;
                }
                parse_str($p['query'] ?? '', $q);
                foreach ($q as $k => $v) {
                    if ((string) $request->query($k) !== (string) $v) {
                        continue 2;
                    }
                }
                self::record($job['key'], $ok, $seconds, 'url');

                return;
            }
        } catch (\Throwable) {
        }
    }

    /** Last run of a job as shown in the UI, or null if it never ran. */
    public static function lastRun(array $job): ?array
    {
        $d = json_decode((string) AppSetting::get("cron_{$job['key']}_last", ''), true);
        if (! is_array($d) || empty($d['at'])) {
            return null;
        }
        $at = Carbon::parse($d['at'])->setTimezone(config('app.timezone'));
        $data = json_decode((string) AppSetting::get("cron_{$job['key']}_last_data", ''), true);
        $dataAt = is_array($data) && ! empty($data['at']) ? Carbon::parse($data['at'])->setTimezone(config('app.timezone')) : null;

        return [
            'data_note' => $dataAt ? (string) $data['note'] : null, 'data_at' => $dataAt?->format('d M H:i'), 'data_ago' => $dataAt?->diffForHumans(),
            'at' => $at->format('d M Y, H:i:s'), 'at_raw' => $at->format('Y-m-d H:i:s'), 'ago' => $at->diffForHumans(),
            'ok' => (bool) ($d['ok'] ?? false), 'seconds' => (float) ($d['seconds'] ?? 0), 'via' => $d['via'] ?? 'scheduler',
            'skipped' => (bool) ($d['skipped'] ?? false), 'note' => $d['note'] ?? null,
        ];
    }

    /** Sub-minute interval in seconds (5/10/15/20/30), or 0 when the job runs on a minute-based schedule. */
    public static function seconds(array $job): int
    {
        $s = (int) AppSetting::get("cron_{$job['key']}_seconds", '0');

        return in_array($s, config('cron_jobs.seconds'), true) ? $s : 0;
    }

    /** Apply a sub-minute frequency to a scheduler event. */
    public static function everySeconds($event, int $seconds)
    {
        return match ($seconds) {
            5 => $event->everyFiveSeconds(),
            10 => $event->everyTenSeconds(),
            15 => $event->everyFifteenSeconds(),
            20 => $event->everyTwentySeconds(),
            default => $event->everyThirtySeconds(),
        };
    }

    /** Human readable schedule, e.g. "Every 10 sec", "Every 5 min", "Cron: 0 2 * * *". */
    public static function scheduleText(array $job): string
    {
        if ($s = self::seconds($job)) {
            return "Every {$s} sec";
        }
        if ($e = self::expr($job)) {
            return "Cron: {$e}";
        }
        $m = self::minutes($job);

        return $m < 60 ? "Every {$m} min" : ($m === 60 ? 'Every hour' : ($m < 1440 ? 'Every '.($m / 60).' hours' : 'Daily'));
    }

    /** Next time the scheduler will run an enabled job, formatted in the app timezone (null if off / sub-minute). */
    public static function nextRun(array $job, int $index): ?string
    {
        if (! self::enabled($job) || self::seconds($job)) {
            return null;
        }
        try {
            return Carbon::instance(
                (new CronExpression(self::schedule($job, $index)))->getNextRunDate('now', 0, false, config('app.timezone'))
            )->format('d M Y, H:i');
        } catch (\Throwable) {
            return null;
        }
    }

    /** The cron job (and its last run) that keeps a dashboard sync entity up to date, or null. */
    public static function forEntity(string $entityType): ?array
    {
        foreach (config('cron_jobs.entities', []) as $key => $types) {
            if (! in_array($entityType, $types, true)) {
                continue;
            }
            foreach (self::jobs() as $job) {
                if ($job['key'] === $key) {
                    return [
                        'label' => $job['label'], 'enabled' => self::enabled($job),
                        'schedule' => self::scheduleText($job), 'last' => self::lastRun($job),
                    ];
                }
            }
        }

        return null;
    }

    public static function enabled(array $job): bool
    {
        return AppSetting::get("cron_{$job['key']}_enabled", '0') === '1';
    }

    public static function minutes(array $job): int
    {
        $m = (int) AppSetting::get("cron_{$job['key']}_minutes", (string) $job['minutes']);

        return self::validMinutes($m) ? $m : (int) $job['minutes'];
    }

    public static function expr(array $job): string
    {
        $e = trim((string) AppSetting::get("cron_{$job['key']}_expr", ''));

        return ($e !== '' && CronExpression::isValidExpression($e)) ? $e : '';
    }

    /** 1-59 minutes, or whole hours up to 24h. */
    public static function validMinutes(int $m): bool
    {
        return $m >= 1 && $m <= 1440 && ($m < 60 || $m % 60 === 0);
    }

    /** Final cron expression for a job: custom expression wins, else "every N minutes" with a staggered start. */
    public static function schedule(array $job, int $index): string
    {
        return self::expr($job) ?: self::expression(self::minutes($job), $index);
    }

    /** Cron expression for "every N minutes"; start minute is staggered per job so they never all fire together. */
    public static function expression(int $minutes, int $index): string
    {
        if ($minutes <= 1) {
            return '* * * * *';
        }
        $o = $index % min($minutes, 60);
        if ($minutes < 60) {
            return "{$o}-59/{$minutes} * * * *";
        }
        if ($minutes >= 1440) {
            return "{$o} 0 * * *";
        }

        return "{$o} */".intdiv($minutes, 60).' * * *';
    }

    /** Whether the scheduler should run this job right now. Never throws (DB may be unavailable). */
    public static function due(array $job): bool
    {
        try {
            return self::enabled($job) && self::pausedReason($job) === null
                && (! empty($job['custom']) || ! in_array($job['key'], self::idleJobKeys(), true));
        } catch (\Throwable) {
            return false;
        }
    }

    /** Why a job is on hold although it is switched on (null = go). Nothing pauses a job any more. */
    public static function pausedReason(array $job): ?string
    {
        return null;
    }

    /**
     * Why a listed job is not running (null = it is active): its own switch is off, or (optional $paused) its account is paused.
     * Pure, so it can be tested without a database.
     */
    public static function offReason(array $job, bool $enabled, ?string $paused = null): ?string
    {
        return $enabled ? $paused : 'Job switch is off';
    }

    /**
     * Every job the company can see, with whether it is running and, when not, why (voice agent / reports).
     *
     * @return list<array{key: string, group: string, label: string, schedule: string, active: bool, reason: ?string, last_ago: ?string, last_ok: ?bool, errors: int}>
     */
    public static function statusList(): array
    {
        return collect(self::visibleJobs())->map(function ($j) {
            $reason = self::offReason($j, self::enabled($j), self::pausedReason($j));
            $last = self::lastRun($j);

            return [
                'key' => $j['key'], 'group' => (string) $j['group'], 'label' => (string) $j['label'],
                'schedule' => (string) self::scheduleText($j),
                'active' => $reason === null, 'reason' => $reason,
                'last_ago' => $last['ago'] ?? null, 'last_ok' => isset($last['ok']) ? (bool) $last['ok'] : null,
                'errors' => (int) self::errorCount($j),
            ];
        })->values()->all();
    }

    /**
     * Jobs the company does not even see (so they never run). None are hidden any more.
     *
     * @return list<array{label: string, reason: string}>
     */
    public static function hiddenList(): array
    {
        return [];
    }

    public static function props(bool $reveal): array
    {
        $key = self::accessKey();

        return [
            'baseUrl' => rtrim((string) config('app.url'), '/'),
            'hasKey' => $key !== '',
            'keySource' => self::keySource(),
            'accessKey' => $reveal ? $key : null,
            'intervals' => config('cron_jobs.intervals'),
            'commands' => self::allowedCommands(),
            'groups' => self::groups(),
            'basePath' => base_path(),
            'secondsOptions' => config('cron_jobs.seconds'),
            'jobs' => collect(self::visibleJobs())->map(fn ($j, $i) => [
                'key' => $j['key'], 'group' => $j['group'], 'label' => $j['label'], 'command' => $j['command'],
                'url' => $j['url'], 'type' => $j['type'] ?? 'command', 'send_key' => ! empty($j['send_key']),
                'custom' => ! empty($j['custom']),
                'enabled' => self::enabled($j), 'minutes' => self::minutes($j), 'expr' => self::expr($j),
                'last' => self::lastRun($j), 'last_error' => self::lastError($j), 'error_count' => self::errorCount($j),
                'seconds' => self::seconds($j), 'schedule_text' => self::scheduleText($j), 'next' => self::nextRun($j, $i),
                'entities' => config('cron_jobs.entities.'.$j['key'], []),
            ])->values()->all(),
        ];
    }
}
