<?php

namespace Modules\Company\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Company\Models\Company;
use Modules\Core\Tenancy\TenantManager;

/**
 * Resolves which company the logged-in user is working in.
 * Super admins and developers may use any active company and switch between them;
 * everyone else is pinned to the first company they are assigned to.
 */
class CurrentCompany
{
    public const SESSION_KEY = 'company_id';

    /** Per-request memos: these resolve on every Gate check / settings read, so they must not hit the database each time. */
    private array $menuKeysMemo = [];

    private array $allowedMemo = [];

    private array $currentMemo = [];

    /** Forget everything resolved so far (company switch, cron/CLI force, tests). */
    public function flush(): void
    {
        $this->menuKeysMemo = [];
        $this->allowedMemo = [];
        $this->currentMemo = [];
        $this->idMemoKey = null;
    }

    private ?string $idMemoKey = null;

    private int $idMemo = 0;

    /** Company forced for cron/CLI work, where there is no session or user. */
    private ?int $forcedId = null;

    public function allowed(?User $user = null)
    {
        $user ??= auth()->user();
        if (! $user) {
            return collect();
        }

        return $this->allowedMemo[$user->id] ??= $this->loadAllowed($user);
    }

    private function loadAllowed(User $user)
    {
        $q = Company::where('is_active', true)->orderBy('name');

        if (! $user->seesAllCompanies()) {
            $q->whereIn('id', DB::table('company_user')->where('user_id', $user->id)->pluck('company_id'));
        }

        return $q->get(['id', 'name', 'slug', 'accent']);
    }

    public function canUse(int $companyId, ?User $user = null): bool
    {
        return $this->allowed($user)->contains('id', $companyId);
    }

    public function current(?User $user = null): ?Company
    {
        $user ??= auth()->user();
        $key = ($user?->id ?? '-').'|'.$this->sessionId().'|'.(int) ($user?->current_company_id ?? 0);
        if (! array_key_exists($key, $this->currentMemo)) {
            $this->currentMemo[$key] = $this->resolveCurrent($user);
        }

        return $this->currentMemo[$key];
    }

    private function resolveCurrent(?User $user): ?Company
    {
        $allowed = $this->allowed($user);

        // Users who cannot switch are pinned to their first company; the session value is ignored.
        if (! $user || ! $user->canSwitchCompany()) {
            return $allowed->first();
        }

        // Session value first, then the company saved on the user, then the first allowed one.
        return $allowed->firstWhere('id', $this->sessionId())
            ?? $allowed->firstWhere('id', (int) $user->current_company_id)
            ?? $allowed->first();
    }

    /**
     * Id used to scope data. Cron/CLI: the forced company; web: the current company
     * (0 when there is none, so nothing leaks to a user without a company).
     */
    public function id(): int
    {
        if ($this->forcedId !== null) {
            return $this->forcedId;
        }

        // Memoised per (user, session company): id() is called for every settings read.
        $key = (auth()->id() ?? '-').'|'.$this->sessionId();
        if ($this->idMemoKey !== $key) {
            $this->idMemo = (int) ($this->current()?->id ?? 0);
            $this->idMemoKey = $key;
        }

        return $this->idMemo;
    }

    /** Run $fn with $companyId pinned (cron/CLI), then restore whatever was pinned before. */
    public function runAs(int $companyId, \Closure $fn): mixed
    {
        $previous = $this->forcedId;
        $this->force($companyId);
        try {
            return $fn();
        } finally {
            $this->force($previous);
        }
    }

    /** True when a company can be resolved (forced, or a logged-in user). Without it queries stay unscoped. */
    public function hasContext(): bool
    {
        return $this->forcedId !== null || auth()->check();
    }

    /** Pin the company for cron/CLI work. Pass null to release. */
    public function force(?int $companyId): void
    {
        $this->forcedId = $companyId;
        $this->flush();
        // Cron/CLI: point the tenant connection at this company's database (no-op until it is ready).
        TenantManager::connectById($companyId);
    }

    public const DEFAULT_DOWN_MESSAGE = 'We are carrying out scheduled maintenance to keep your system running smoothly.';

    /** Seconds the down state is cached in-process (the scheduler / DB guard ask very often). */
    private const DOWN_TTL = 2;

    private ?array $downMemo = null;

    private float $downLoaded = 0.0;

    /**
     * True when a company is "down" (maintenance): either that company's own switch or the
     * system-wide "down all" switch is on, and its auto-up time (if any) has not passed yet.
     * Cron/sync, DB writes and the web UI all check this.
     */
    public function isDown(?int $companyId = null): bool
    {
        $s = $this->downState();

        return $s['system'] !== null || array_key_exists($companyId ?? $this->id(), $s['companies']);
    }

    /** True when every company has been taken down at once. */
    public function systemDown(): bool
    {
        return $this->downState()['system'] !== null;
    }

    /**
     * Everything the maintenance page and admin screens need about a down company, or null when it is up:
     * message, since (Carbon|null), until (Carbon|null = manual up), system (true when "down all" is on).
     * When both the company and "down all" are on, the company stays down until BOTH have ended.
     */
    public function downInfo(?int $companyId = null): ?array
    {
        $s = $this->downState();
        $own = $s['companies'][$companyId ?? $this->id()] ?? null;
        $sys = $s['system'];
        if (! $own && ! $sys) {
            return null;
        }

        if ($own && $sys) {
            $until = ($own['until'] && $sys['until']) ? max($own['until'], $sys['until']) : null;
        } else {
            $until = ($own ?? $sys)['until'];
        }

        return [
            'message' => ($own['message'] ?? null) ?: ($sys['message'] ?? null) ?: self::DEFAULT_DOWN_MESSAGE,
            'since' => $own['since'] ?? $sys['since'] ?? null,
            'until' => $until,
            'system' => (bool) $sys,
        ];
    }

    /** Message shown on the maintenance page: the company's own, else the system one, else a default. */
    public function downMessage(?int $companyId = null): string
    {
        return $this->downInfo($companyId)['message'] ?? self::DEFAULT_DOWN_MESSAGE;
    }

    /** The "down all" state (message, since, until) or null. For the Companies page. */
    public function systemInfo(): ?array
    {
        return $this->downState()['system'];
    }

    /** Drop the cached down state (after a toggle, so the change shows at once). */
    public function forgetDown(): void
    {
        $this->downMemo = null;
    }

    private function downState(): array
    {
        $now = microtime(true);
        if ($this->downMemo === null || ($now - $this->downLoaded) > self::DOWN_TTL) {
            // A database restore in progress: kept in the cache (the restore never touches it), because app_settings / companies are
            // being dropped and refilled while it runs. Freezes everything (central restore) or the listed companies only.
            $freeze = null;
            try {
                $f = Cache::get('db_restore_freeze');
                $freeze = is_array($f) ? $f : null;
            } catch (\Throwable) {
            }
            $frozen = ['message' => 'The database is being restored. Back in a few minutes.', 'since' => $freeze && isset($freeze['since']) ? Carbon::createFromTimestamp((int) $freeze['since']) : null, 'until' => null];
            if ($freeze && ! empty($freeze['all'])) {
                $this->downMemo = ['system' => $frozen, 'companies' => []];
                $this->downLoaded = $now;

                return $this->downMemo;
            }
            try {
                $app = DB::table('app_settings')->whereNull('company_id')->whereNull('deleted_at')
                    ->whereIn('setting_key', ['system_down', 'system_down_message', 'system_down_at', 'system_down_until'])
                    ->pluck('setting_value', 'setting_key');
                $sysUntil = $this->parseTime($app['system_down_until'] ?? null);
                // "Down all" is on only while its auto-up time (if any) is still in the future.
                $system = (($app['system_down'] ?? '0') === '1' && (! $sysUntil || $sysUntil->isFuture()))
                    ? ['message' => $app['system_down_message'] ?? null, 'since' => $this->parseTime($app['system_down_at'] ?? null), 'until' => $sysUntil]
                    : null;

                $companies = [];
                $rows = DB::table('companies')->whereNull('deleted_at')->where('is_down', true)
                    ->where(fn ($q) => $q->whereNull('down_until')->orWhere('down_until', '>', now()))
                    ->get(['id', 'down_message', 'down_at', 'down_until']);
                foreach ($rows as $r) {
                    $companies[(int) $r->id] = ['message' => $r->down_message, 'since' => $this->parseTime($r->down_at), 'until' => $this->parseTime($r->down_until)];
                }

                foreach ((array) ($freeze['companies'] ?? []) as $id) {
                    $companies[(int) $id] = $frozen;
                }
                $this->downMemo = ['system' => $system, 'companies' => $companies];
            } catch (\Throwable) {
                // Columns not migrated yet (or tables being restored): only a restore freeze can be down.
                $this->downMemo = ['system' => null, 'companies' => array_fill_keys(array_map('intval', (array) ($freeze['companies'] ?? [])), $frozen)];
            }
            $this->downLoaded = $now;
        }

        return $this->downMemo;
    }

    private function parseTime(mixed $v): ?Carbon
    {
        try {
            return $v ? Carbon::parse($v) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function switchTo(int $companyId): bool
    {
        $user = auth()->user();
        if (! $user || ! $user->canSwitchCompany() || ! $this->canUse($companyId)) {
            return false;
        }
        session([self::SESSION_KEY => $companyId]);
        // Persist on the user so the choice is still there after the next login.
        $user->forceFill(['current_company_id' => $companyId])->saveQuietly();
        $this->flush();

        return true;
    }

    /** Menu keys the current company has been given (empty when the user has no company). */
    public function menuKeys(?User $user = null): array
    {
        $company = $this->current($user);
        if (! $company) {
            return [];
        }

        return $this->menuKeysMemo[$company->id] ??= $company->menuKeys();
    }

    private function sessionId(): int
    {
        try {
            return (int) session(self::SESSION_KEY);
        } catch (\Throwable) {
            return 0;
        }
    }
}
