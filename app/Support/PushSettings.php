<?php

namespace App\Support;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\VAPID;

/**
 * Push notification settings (Settings > Notifications, super admin only), kept as global app_settings rows
 * (company_id NULL) like ReverbSettings. The VAPID private key is stored encrypted (SecretCrypt) and never sent to the browser.
 */
final class PushSettings
{
    public const KEYS = ['push_enabled', 'push_provider', 'push_events', 'push_roles', 'push_recipients', 'push_vapid_public', 'push_vapid_private', 'push_vapid_subject', 'push_fcm_account', 'push_fcm_web', 'push_sound', 'push_sound_library'];

    /** Built-in tones (generated in the browser, see resources/js/composables/alertSound.js): the starting sound library. */
    public const SOUNDS = ['chime' => 'Chime', 'beep' => 'Beep', 'alarm' => 'Alarm'];

    public const LEVELS = ['critical' => 'Critical', 'high' => 'High', 'normal' => 'Normal'];

    private const DEFAULT_SOUNDS = ['default' => 'chime', 'levels' => ['critical' => 'alarm', 'high' => 'alarm', 'normal' => 'chime']];

    /** Level of each event until the admin changes it. */
    public const EVENT_LEVELS = [
        'cron_failed' => 'critical', 'db_error' => 'critical', 'db_changes' => 'critical', 'login_locked' => 'critical', 'login_blocked' => 'critical', 'security_scan' => 'critical', 'system' => 'critical',
        'sync_result' => 'high', 'backup' => 'high', 'api_failed' => 'high', 'queue_failed' => 'high', 'pin_failed' => 'high', 'shopify_version' => 'high',
        'login_failed' => 'high', 'user_changes' => 'normal',
    ];

    /** event => [label, help]. */
    public const EVENTS = [
        'cron_failed' => ['Cron job failed', 'A cron job keeps failing (same moment the developer email goes out).'],
        'sync_result' => ['Sync failed / recovered', 'A sync job run failed (at most one push per job every 15 minutes), and when it works again.'],
        'shopify_version' => ['Shopify version alert', 'The Shopify API version is ending, retired, or a newer one is available.'],
        'system' => ['System down / database unlocked', 'The whole system is put in maintenance, or migrations / database tools are unlocked.'],
        'login_locked' => ['Login locked (brute force)', 'An IP address is locked for 60 seconds after too many wrong sign-in attempts (the number is set in Settings > General > Login protection).'],
        'login_blocked' => ['IP blocked permanently', 'An IP address is blocked for good (403 on every page) after too many consecutive wrong sign-in attempts. Unblock it in Login Security.'],
        'login_failed' => ['Failed / unauthorized sign-in', 'A wrong password, unknown user, blocked IP or wrong 2FA code (at most one push per IP every 15 minutes).'],
        'db_changes' => ['Database changes', 'A table or column is dropped, emptied or renamed, rows are deleted, a database process is killed, or a migration run fails.'],
        'db_error' => ['Database errors', 'Lock wait timeout, deadlock, too many connections or lost connection (at most one push per error type every 30 minutes). Cannot be sent when the database is completely down.'],
        'backup' => ['Backup / restore', 'A database backup fails (at most one push an hour), or a database restore starts, finishes or fails.'],
        'api_failed' => ['ERPLY / Shopify connection failed', 'The access token or credentials are rejected (expired or wrong). At most one push per service an hour.'],
        'queue_failed' => ['Failed queue jobs', 'Ten or more jobs are in the failed list (at most one push an hour).'],
        'user_changes' => ['User / role changes', 'A user or a role is created, edited, switched on/off, deleted or restored.'],
        'pin_failed' => ['Wrong master password', 'Someone enters a wrong master password (PIN) for a risky action, and when it gets locked after 5 tries (at most one push per user every 15 minutes).'],
        'security_scan' => ['Security scan alert', 'The file scan finds a new critical or high finding (possible compromise). Sent only when the set of findings changes.'],
    ];

    private const CACHE_KEY = 'push.settings';

    /** @return array<string, string> */
    public static function stored(): array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, fn () => DB::table('app_settings')
                ->whereNull('company_id')->whereNull('deleted_at')->whereIn('setting_key', self::KEYS)
                ->pluck('setting_value', 'setting_key')->filter(fn ($v) => $v !== null && $v !== '')->all());
        } catch (\Throwable) {
            return [];
        }
    }

    public static function enabled(): bool
    {
        return (self::stored()['push_enabled'] ?? '0') === '1';
    }

    public static function provider(): string
    {
        return self::stored()['push_provider'] ?? 'webpush';
    }

    public static function eventOn(string $event): bool
    {
        $events = json_decode(self::stored()['push_events'] ?? '', true);

        return is_array($events) ? (bool) ($events[$event] ?? false) : true; // all on until the admin changes it
    }

    /**
     * The sound library: built-in tones (until the admin removes them) plus uploaded audio files.
     *
     * @return list<array{id: string, name: string, path: ?string}>
     */
    public static function library(): array
    {
        $saved = json_decode(self::stored()['push_sound_library'] ?? '', true);
        if (! is_array($saved)) {
            return array_map(fn ($id, $name) => ['id' => $id, 'name' => $name, 'path' => null], array_keys(self::SOUNDS), self::SOUNDS);
        }

        return array_values(array_filter(array_map(
            fn ($e) => is_array($e) && is_string($e['id'] ?? null) && is_string($e['name'] ?? null)
                ? ['id' => $e['id'], 'name' => $e['name'], 'path' => is_string($e['path'] ?? null) ? $e['path'] : null] : null,
            $saved,
        )));
    }

    /** id => label for every selectable sound, "none" first. @return array<string, string> */
    public static function soundOptions(): array
    {
        $out = ['none' => 'None (silent)'];
        foreach (self::library() as $e) {
            $out[$e['id']] = $e['name'];
        }

        return $out;
    }

    /** id => audio URL of the uploaded files (the browser plays these; built-in tones are synthesised). @return array<string, string> */
    public static function soundUrls(): array
    {
        $out = [];
        foreach (self::library() as $e) {
            if ($e['path']) {
                $out[$e['id']] = (string) SoundFile::url($e['path']);
            }
        }

        return $out;
    }

    public static function addSound(string $name, string $path): string
    {
        $id = 'f_'.bin2hex(random_bytes(4));
        $lib = self::library();
        $lib[] = ['id' => $id, 'name' => $name, 'path' => $path];
        self::put(['push_sound_library' => json_encode($lib)]);

        return $id;
    }

    /** Remove a sound (and its file); levels / default that used it fall back on the next read. */
    public static function removeSound(string $id): bool
    {
        $lib = self::library();
        $gone = array_values(array_filter($lib, fn ($e) => $e['id'] === $id));
        if (! $gone) {
            return false;
        }
        SoundFile::delete($gone[0]['path']);
        self::put(['push_sound_library' => json_encode(array_values(array_filter($lib, fn ($e) => $e['id'] !== $id)))]);

        return true;
    }

    /** @return array{default: string, levels: array<string, string>, events: array<string, string>} the saved sound settings, completed with defaults */
    public static function sounds(): array
    {
        $s = json_decode(self::stored()['push_sound'] ?? '', true);
        $s = is_array($s) ? $s : [];
        $valid = self::soundOptions();
        $pick = fn ($v, $fallback) => is_string($v) && isset($valid[$v]) ? $v : (isset($valid[$fallback]) ? $fallback : 'none');
        $levels = [];
        foreach (array_keys(self::LEVELS) as $l) {
            $levels[$l] = $pick($s['levels'][$l] ?? null, self::DEFAULT_SOUNDS['levels'][$l]);
        }
        $events = [];
        foreach ((array) ($s['events'] ?? []) as $event => $level) {
            if (isset(self::EVENTS[$event]) && isset(self::LEVELS[$level])) {
                $events[$event] = $level;
            }
        }

        return ['default' => $pick($s['default'] ?? null, self::DEFAULT_SOUNDS['default']), 'levels' => $levels, 'events' => $events];
    }

    /** critical / high / normal (custom events and unknown keys are normal). */
    public static function levelOf(string $event): string
    {
        return self::sounds()['events'][$event] ?? self::EVENT_LEVELS[$event] ?? 'normal';
    }

    /** The sound key an alert of this level plays. */
    public static function soundForLevel(string $level): string
    {
        $s = self::sounds();

        return $s['levels'][$level] ?? $s['default'];
    }

    /** The sound key an alert of this event plays. */
    public static function soundFor(string $event): string
    {
        $s = self::sounds();

        return $s['levels'][self::levelOf($event)] ?? $s['default'];
    }

    /** Event => level for every event (shared with the browser). @return array<string, string> */
    public static function eventLevels(): array
    {
        $out = [];
        foreach (array_keys(self::EVENTS) as $event) {
            $out[$event] = self::levelOf($event);
        }

        return $out;
    }

    /** Role slugs of the default recipient set (kept for older callers). @return list<string> */
    public static function roles(): array
    {
        return self::recipientSet(null)['roles'];
    }

    /** Roles used until recipients are saved the first time: super admin roles and developers. @return list<string> */
    private static function legacyRoles(): array
    {
        $roles = json_decode(self::stored()['push_roles'] ?? '', true);
        if (is_array($roles)) {
            return array_values(array_map('strval', $roles));
        }
        try {
            return Role::query()->where(fn ($q) => $q->where('is_super', true)->orWhere('slug', User::ROLE_DEVELOPER))->pluck('slug')->all();
        } catch (\Throwable) {
            return [User::ROLE_SUPERADMIN, User::ROLE_DEVELOPER];
        }
    }

    /** @param mixed $set @return array{everyone: bool, roles: list<string>, users: list<int>} */
    private static function normalizeSet($set): array
    {
        $set = is_array($set) ? $set : [];

        return [
            'everyone' => (bool) ($set['everyone'] ?? false),
            'roles' => array_values(array_unique(array_map('strval', (array) ($set['roles'] ?? [])))),
            'users' => array_values(array_unique(array_map('intval', (array) ($set['users'] ?? [])))),
        ];
    }

    /**
     * Who gets an event: its own set when the admin made one ("custom"), otherwise the default set.
     * A set is a union: everyone, OR a listed role, OR a listed user.
     *
     * @return array{everyone: bool, roles: list<string>, users: list<int>}
     */
    public static function recipientSet(?string $event): array
    {
        $r = json_decode(self::stored()['push_recipients'] ?? '', true);
        if ($event !== null && is_array($r['events'][$event] ?? null)) {
            return self::normalizeSet($r['events'][$event]);
        }

        return is_array($r['default'] ?? null) ? self::normalizeSet($r['default']) : ['everyone' => false, 'roles' => self::legacyRoles(), 'users' => []];
    }

    public static function includes(User $user, ?string $event): bool
    {
        $set = self::recipientSet($event);

        return $set['everyone'] || in_array((int) $user->id, $set['users'], true) || in_array((string) $user->role, $set['roles'], true);
    }

    /** Is this user a recipient of the default set or of any event's own set? (then he may switch a device on) */
    public static function includesAny(User $user): bool
    {
        if (self::includes($user, null)) {
            return true;
        }
        foreach (array_keys(self::EVENTS) as $event) {
            if (self::includes($user, $event)) {
                return true;
            }
        }

        return false;
    }
    /** @return array{public: string, private: string, subject: string}|null */
    public static function vapid(): ?array
    {
        $s = self::stored();
        $private = SecretCrypt::decrypt($s['push_vapid_private'] ?? '');
        if (empty($s['push_vapid_public']) || $private === '') {
            return null;
        }

        return ['public' => $s['push_vapid_public'], 'private' => $private, 'subject' => $s['push_vapid_subject'] ?? self::defaultSubject()];
    }

    /** The Firebase service account (decrypted), or null while it is not saved / not usable. @return array{project_id: string, client_email: string, private_key: string}|null */
    public static function fcmAccount(): ?array
    {
        $json = json_decode(SecretCrypt::decrypt(self::stored()['push_fcm_account'] ?? ''), true);
        if (! is_array($json) || empty($json['project_id']) || empty($json['client_email']) || empty($json['private_key'])) {
            return null;
        }

        return ['project_id' => (string) $json['project_id'], 'client_email' => (string) $json['client_email'], 'private_key' => (string) $json['private_key']];
    }

    public const FCM_WEB_FIELDS = ['apiKey', 'projectId', 'messagingSenderId', 'appId', 'vapidKey'];

    /** The web app config the browser needs to get a device token (public values), or null while incomplete. @return array<string, string>|null */
    public static function fcmWeb(): ?array
    {
        // Stored encrypted; SecretCrypt::read also accepts a legacy plain-JSON value (re-written encrypted on the next save).
        $w = json_decode(SecretCrypt::read(self::stored()['push_fcm_web'] ?? ''), true);
        if (! is_array($w)) {
            return null;
        }
        $out = [];
        foreach (self::FCM_WEB_FIELDS as $f) {
            $v = trim((string) ($w[$f] ?? ''));
            if ($v === '') {
                return null;
            }
            $out[$f] = $v;
        }

        return $out;
    }

    /** Save the Firebase settings. $serviceAccountJson null keeps the stored key. @param array<string, string> $web */
    public static function saveFcm(?string $serviceAccountJson, array $web): void
    {
        $values = ['push_fcm_web' => SecretCrypt::encrypt((string) json_encode(Arr::only($web, self::FCM_WEB_FIELDS)))];
        if ($serviceAccountJson !== null) {
            $values['push_fcm_account'] = SecretCrypt::encrypt($serviceAccountJson);
        }
        self::put($values);
    }

    /** Forget the Firebase settings; the active provider falls back to Web Push. */
    public static function removeFcm(): void
    {
        $values = ['push_fcm_account' => '', 'push_fcm_web' => ''];
        if (self::provider() === 'fcm') {
            $values['push_provider'] = 'webpush';
        }
        self::put($values);
    }

    /** The public key the browser needs to subscribe (safe to share), or null while not set up. */
    public static function publicKey(): ?string
    {
        return self::stored()['push_vapid_public'] ?? null;
    }

    public static function defaultSubject(): string
    {
        $url = (string) config('app.url');
        if (str_starts_with($url, 'https://')) {
            return $url;
        }

        return 'mailto:admin@'.(parse_url($url, PHP_URL_HOST) ?: 'localhost.test');
    }

    /** Values for the settings form (the private key is never sent back). */
    public static function form(): array
    {
        $s = self::stored();
        $events = [];
        foreach (self::EVENTS as $key => [$label, $help]) {
            $events[] = ['key' => $key, 'label' => $label, 'help' => $help, 'on' => self::eventOn($key), 'level' => self::levelOf($key)];
        }

        return [
            'sounds' => self::sounds() + ['options' => self::soundOptions(), 'library' => array_map(fn ($e) => ['id' => $e['id'], 'name' => $e['name'], 'url' => $e['path'] ? SoundFile::url($e['path']) : null], self::library()), 'level_labels' => self::LEVELS],
            'enabled' => self::enabled(),
            'provider' => self::provider(),
            'events' => $events,
            'roles' => self::roles(),
            'all_roles' => self::allRoles(),
            'all_users' => self::allUsers(),
            'recipients' => ['default' => self::recipientSet(null), 'events' => self::eventSets()],
            'fcm' => (function () {
                $a = self::fcmAccount();

                return ['has_account' => $a !== null, 'project_id' => $a['project_id'] ?? '', 'client_email' => $a['client_email'] ?? '', 'web' => self::fcmWeb() ?? array_fill_keys(self::FCM_WEB_FIELDS, '')];
            })(),
            'public_key' => $s['push_vapid_public'] ?? '',
            'has_private_key' => ! empty($s['push_vapid_private']),
            'subject' => $s['push_vapid_subject'] ?? self::defaultSubject(),
            'https' => str_starts_with((string) config('app.url'), 'https://'),
            'app_url' => (string) config('app.url'),
        ];
    }

    /** @return list<array{slug: string, name: string, company: string}> Admin / User exist once per company, so each carries its company. */
    public static function allRoles(): array
    {
        try {
            $companies = \Modules\Company\Models\Company::query()->pluck('name', 'id');

            return Role::query()->where('is_active', true)->orderBy('name')->get(['slug', 'name', 'company_id'])
                ->map(fn ($r) => ['slug' => $r->slug, 'name' => $r->name, 'company' => $r->company_id ? (string) ($companies[$r->company_id] ?? 'Company #'.$r->company_id) : 'System'])
                ->sortBy([['company', 'asc'], ['name', 'asc']])->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** Active users for the picker (capped). @return list<array{id: int, name: string, email: string, role: string}> */
    public static function allUsers(): array
    {
        try {
            return User::query()->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name', 'email', 'role'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->name, 'email' => (string) $u->email, 'role' => (string) $u->role])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** The events that have their own recipients (others use the default). @return array<string, array{everyone: bool, roles: list<string>, users: list<int>}> */
    private static function eventSets(): array
    {
        $r = json_decode(self::stored()['push_recipients'] ?? '', true);
        $out = [];
        foreach (array_keys(self::EVENTS) as $event) {
            if (is_array($r['events'][$event] ?? null)) {
                $out[$event] = self::normalizeSet($r['events'][$event]);
            }
        }

        return $out;
    }
    /** @param array<string, mixed> $in validated: enabled, provider, events[key]=bool, roles[], subject */
    public static function save(array $in): void
    {
        $events = [];
        foreach (array_keys(self::EVENTS) as $key) {
            $events[$key] = (bool) ($in['events'][$key] ?? false);
        }
        $current = self::sounds();
        $sound = [
            'default' => $in['sounds']['default'] ?? $current['default'],
            'levels' => array_merge($current['levels'], (array) ($in['sounds']['levels'] ?? [])),
            // Only overrides that differ from the built-in level are kept.
            'events' => array_filter((array) ($in['sounds']['events'] ?? $current['events']), fn ($level, $event) => (self::EVENT_LEVELS[$event] ?? 'normal') !== $level, ARRAY_FILTER_USE_BOTH),
        ];
        self::put([
            'push_sound' => json_encode($sound),
            'push_enabled' => ! empty($in['enabled']) ? '1' : '0',
            'push_provider' => (string) ($in['provider'] ?? 'webpush'),
            'push_events' => json_encode($events),
            'push_recipients' => json_encode(self::cleanRecipients((array) ($in['recipients'] ?? []))),
            'push_vapid_subject' => trim((string) ($in['subject'] ?? '')) ?: self::defaultSubject(),
        ]);
    }

    /** @param array<string, mixed> $in {default: set, events: {event: set}} @return array{default: array, events: array} */
    private static function cleanRecipients(array $in): array
    {
        $events = [];
        foreach (array_keys(self::EVENTS) as $event) {
            if (is_array($in['events'][$event] ?? null)) {
                $events[$event] = self::normalizeSet($in['events'][$event]);
            }
        }

        return ['default' => self::normalizeSet($in['default'] ?? []), 'events' => $events];
    }

    /**
     * A new VAPID key pair (base64url). Uses the push library; where OpenSSL has no config file (typical on Windows / Laragon:
     * "Unable to create the key") it makes the same P-256 key itself with a config file found next to PHP.
     *
     * @return array{publicKey: string, privateKey: string}
     */
    public static function createKeys(): array
    {
        try {
            return VAPID::createVapidKeys();
        } catch (\Throwable $first) {
            $dir = dirname(PHP_BINARY);
            foreach ([getenv('OPENSSL_CONF') ?: '', $dir.'/extras/ssl/openssl.cnf', $dir.'/openssl.cnf', 'C:/xampp/php/extras/ssl/openssl.cnf'] as $cnf) {
                if ($cnf === '' || ! is_file($cnf)) {
                    continue;
                }
                $key = @openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'config' => $cnf]);
                $ec = $key ? (openssl_pkey_get_details($key)['ec'] ?? null) : null;
                if ($ec && strlen($ec['d']) === 32) {
                    $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

                    return ['publicKey' => $b64("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)), 'privateKey' => $b64($ec['d'])];
                }
            }
            throw new \RuntimeException('Could not create the keys: OpenSSL cannot make an EC key on this server (no openssl.cnf found). Set OPENSSL_CONF to your openssl.cnf and restart the web server.', 0, $first);
        }
    }

    /** New VAPID key pair. Old devices cannot be reached with it, so they are removed by the caller. */
    public static function generateKeys(): void
    {
        $keys = self::createKeys();
        self::put([
            'push_vapid_public' => $keys['publicKey'],
            'push_vapid_private' => SecretCrypt::encrypt($keys['privateKey']),
        ]);
    }

    /** @param array<string, string> $values */
    private static function put(array $values): void
    {
        foreach ($values as $key => $value) {
            $row = DB::table('app_settings')->whereNull('company_id')->where('setting_key', $key)->first();
            if ($row) {
                DB::table('app_settings')->where('id', $row->id)->update(['setting_value' => $value, 'deleted_at' => null]);
            } else {
                DB::table('app_settings')->insert(['company_id' => null, 'setting_key' => $key, 'setting_value' => $value]);
            }
        }
        Cache::forget(self::CACHE_KEY);
    }
}
