<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Middleware\RequireMasterPin;
use App\Support\Push\PushProviders;
use App\Support\PushNotifier;
use App\Support\PushSettings;
use App\Support\SoundFile;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\PushBroadcast;
use Modules\Settings\Models\PushDevice;
use Modules\Settings\Services\SchemaAudit;

/**
 * Settings > Notifications tab (super admin only, menu key "settings-push"): provider, events, roles, VAPID keys and every device.
 * Generating keys needs the master password. Every change is written to the Activity Log (category "push").
 */
class PushAdminController extends Controller
{
    private const CATEGORY = 'push';

    public function index()
    {
        return Inertia::render('Settings::Index', [
            'tab' => 'push',
            'pageTitle' => 'Settings',
            'push' => [
                'form' => PushSettings::form(),
                'canWrite' => Gate::allows('menu-write', 'settings-push'),
                'providers' => self::providerList(),
                'planned' => PushProviders::planned(),
                'devices' => self::deviceList(),
            ],
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'provider' => ['required', 'string', 'in:'.implode(',', array_keys(PushProviders::all()))],
            'events' => ['nullable', 'array'],
            'events.*' => ['boolean'],
            'recipients' => ['nullable', 'array'],
            'recipients.default' => ['nullable', 'array'],
            'recipients.default.everyone' => ['nullable', 'boolean'],
            'recipients.default.roles' => ['nullable', 'array'],
            'recipients.default.roles.*' => ['string', 'max:100'],
            'recipients.default.users' => ['nullable', 'array'],
            'recipients.default.users.*' => ['integer'],
            'recipients.events' => ['nullable', 'array'],
            'recipients.events.*' => ['nullable', 'array'],
            'recipients.events.*.everyone' => ['nullable', 'boolean'],
            'recipients.events.*.roles' => ['nullable', 'array'],
            'recipients.events.*.roles.*' => ['string', 'max:100'],
            'recipients.events.*.users' => ['nullable', 'array'],
            'recipients.events.*.users.*' => ['integer'],
            'subject' => ['nullable', 'string', 'max:255', 'regex:/^(https:\/\/|mailto:).+/i'],
            'sounds' => ['nullable', 'array'],
            'sounds.default' => ['nullable', 'string', 'in:'.implode(',', array_keys(PushSettings::soundOptions()))],
            'sounds.levels' => ['nullable', 'array'],
            'sounds.levels.*' => ['string', 'in:'.implode(',', array_keys(PushSettings::soundOptions()))],
            'sounds.events' => ['nullable', 'array'],
            'sounds.events.*' => ['string', 'in:'.implode(',', array_keys(PushSettings::LEVELS))],
        ]);

        if ($data['enabled'] && ! PushProviders::get($data['provider'])?->isConfigured()) {
            return back()->withErrors(['enabled' => 'Generate the keys first, then switch notifications on.']);
        }
        $before = PushSettings::form();
        PushSettings::save($data);
        $after = PushSettings::form();

        $changed = [];
        foreach (['enabled', 'provider', 'recipients', 'subject', 'sounds'] as $f) {
            if (json_encode($before[$f]) !== json_encode($after[$f])) {
                $changed[] = $f;
            }
        }
        if (json_encode($before['events']) !== json_encode($after['events'])) {
            $changed[] = 'events';
        }
        SchemaAudit::record($request, self::CATEGORY, 'settings_saved', 'Push notification settings saved'.($changed ? ' ('.implode(', ', $changed).')' : ' (no change)'), [
            'enabled' => $after['enabled'], 'provider' => $after['provider'], 'default_everyone' => $after['recipients']['default']['everyone'], 'default_roles' => implode(',', $after['recipients']['default']['roles']), 'default_users' => count($after['recipients']['default']['users']), 'custom_events' => implode(',', array_keys($after['recipients']['events'])), 'changed' => implode(', ', $changed),
        ], ActivityLogger::WARNING);

        return back()->with('flash_message', 'Notification settings saved.')->with('flash_type', 'success');
    }

    /** Add an alert sound: a short audio file uploaded by the admin. */
    public function storeSound(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40'], 'file' => SoundFile::rules()]);
        $path = SoundFile::store($request->file('file'));
        $id = PushSettings::addSound(trim($data['name']), $path);
        SchemaAudit::record($request, self::CATEGORY, 'sound_added', 'Alert sound added: '.trim($data['name']), ['id' => $id], ActivityLogger::INFO);

        return back()->with('flash_message', 'Sound added.')->with('flash_type', 'success');
    }

    /** Remove an alert sound; anything that used it falls back to the default tone. */
    public function destroySound(Request $request, string $id)
    {
        $name = collect(PushSettings::library())->firstWhere('id', $id)['name'] ?? null;
        if ($name === null || ! PushSettings::removeSound($id)) {
            return back()->with('flash_message', 'Sound not found.')->with('flash_type', 'danger');
        }
        SchemaAudit::record($request, self::CATEGORY, 'sound_removed', 'Alert sound removed: '.$name, ['id' => $id], ActivityLogger::INFO);

        return back()->with('flash_message', 'Sound removed.')->with('flash_type', 'success');
    }

    /** Generate a new VAPID key pair (master password). Every device is removed: it cannot be reached with the new keys. */
    public function generate(Request $request)
    {
        if ($denied = RequireMasterPin::verify($request)) {
            SchemaAudit::record($request, self::CATEGORY, 'pin_failed', 'Push keys not generated: master password missing or wrong', [], ActivityLogger::WARNING);

            return $denied;
        }
        $removed = PushDevice::query()->where('provider', 'webpush')->count();
        try {
            PushSettings::generateKeys();
        } catch (\Throwable $e) {
            SchemaAudit::record($request, self::CATEGORY, 'keys_failed', 'Push keys could not be generated: '.$e->getMessage(), [], ActivityLogger::ERROR);

            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }
        PushDevice::query()->where('provider', 'webpush')->delete(); // FCM devices do not depend on these keys
        SchemaAudit::record($request, self::CATEGORY, 'keys_generated', 'Push notification keys generated; '.$removed.' device(s) removed (they must switch notifications on again)', ['devices_removed' => $removed], ActivityLogger::WARNING);

        return response()->json(['ok' => true, 'message' => 'New keys generated.', 'public_key' => PushSettings::publicKey(), 'devices' => self::deviceList()]);
    }

    /** Save the Firebase (FCM) credentials: service-account key (master password) + the web app config. Nothing secret is logged. */
    public function saveFcm(Request $request)
    {
        if ($denied = RequireMasterPin::verify($request)) {
            SchemaAudit::record($request, self::CATEGORY, 'pin_failed', 'FCM settings not saved: master password missing or wrong', [], ActivityLogger::WARNING);

            return $denied;
        }
        $data = $request->validate([
            'service_account' => ['nullable', 'string', 'max:20000'],
            'web' => ['required', 'array'],
            'web.apiKey' => ['required', 'string', 'max:300'],
            'web.projectId' => ['required', 'string', 'max:200'],
            'web.messagingSenderId' => ['required', 'string', 'max:100'],
            'web.appId' => ['required', 'string', 'max:300'],
            'web.vapidKey' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{80,100}$/'],
        ], ['web.vapidKey.regex' => 'The Web Push key (VAPID) looks wrong. It is one long key of about 87 characters (letters, digits, - and _), starting with B.']);

        $json = null;
        $raw = trim((string) ($data['service_account'] ?? ''));
        if ($raw !== '') {
            $a = json_decode($raw, true);
            if (! is_array($a) && preg_match('/^[A-Za-z0-9_-]{80,100}$/', $raw)) {
                return response()->json(['ok' => false, 'message' => 'That is a Web Push (VAPID) key, not the service-account file. Paste it in step 3 and use the downloaded .json file here.'], 422);
            }
            if (! is_array($a) || ($a['type'] ?? '') !== 'service_account' || empty($a['project_id']) || empty($a['client_email']) || empty($a['private_key']) || ! openssl_pkey_get_private((string) $a['private_key'])) {
                return response()->json(['ok' => false, 'message' => 'That is not a Firebase service-account key. Download it from Firebase console > Project settings > Service accounts > Generate new private key, and paste the whole JSON file.'], 422);
            }
            $json = json_encode(['type' => 'service_account', 'project_id' => $a['project_id'], 'client_email' => $a['client_email'], 'private_key' => $a['private_key']]);
        } elseif (PushSettings::fcmAccount() === null) {
            return response()->json(['ok' => false, 'message' => 'Paste the service-account key (JSON) first.'], 422);
        }

        $projectId = $json !== null ? json_decode($json, true)['project_id'] : (PushSettings::fcmAccount()['project_id'] ?? null);
        if ($projectId !== null && trim($data['web']['projectId']) !== $projectId) {
            return response()->json(['ok' => false, 'message' => 'The Project ID ("'.trim($data['web']['projectId']).'") is not the project of the service-account key ("'.$projectId.'"). Use the web app and the key of the same Firebase project.'], 422);
        }

        PushSettings::saveFcm($json, array_map('trim', $data['web']));
        $account = PushSettings::fcmAccount();
        SchemaAudit::record($request, self::CATEGORY, 'fcm_saved', 'FCM (Firebase) settings saved for project "'.($account['project_id'] ?? '?').'"'.($json !== null ? ' (new service-account key)' : ''), ['project' => $account['project_id'] ?? null], ActivityLogger::WARNING);

        return response()->json(['ok' => true, 'message' => 'FCM settings saved.', 'fcm' => PushSettings::form()['fcm'], 'providers' => self::providerList()]);
    }

    /** Forget the Firebase credentials (master password); FCM devices are removed and Web Push becomes the active service. */
    public function removeFcm(Request $request)
    {
        if ($denied = RequireMasterPin::verify($request)) {
            SchemaAudit::record($request, self::CATEGORY, 'pin_failed', 'FCM settings not removed: master password missing or wrong', [], ActivityLogger::WARNING);

            return $denied;
        }
        $devices = PushDevice::query()->where('provider', 'fcm')->count();
        PushDevice::query()->where('provider', 'fcm')->delete();
        PushSettings::removeFcm();
        SchemaAudit::record($request, self::CATEGORY, 'fcm_removed', 'FCM (Firebase) settings removed; '.$devices.' device(s) removed', ['devices_removed' => $devices], ActivityLogger::WARNING);

        return response()->json(['ok' => true, 'message' => 'FCM settings removed.', 'fcm' => PushSettings::form()['fcm'], 'provider' => PushSettings::provider(), 'providers' => self::providerList(), 'devices' => self::deviceList()]);
    }

    /** "Check connection": asks Google for an access token and runs a validate-only send. Sends nothing to any device. */
    public function checkFcm()
    {
        $r = (new \App\Support\Push\FcmProvider)->check();

        return response()->json($r, $r['ok'] ? 200 : 422);
    }

    public static function providerList(): array
    {
        return collect(PushProviders::all())->map(fn ($p) => [
            'key' => $p->key(), 'label' => $p->label(), 'description' => $p->description(), 'configured' => $p->isConfigured(),
        ])->values()->all();
    }

    /** Add a phone by its FCM device token (pasted by the admin). Google FCM only; the token is checked with Google before saving. */
    public function addDevice(Request $request)
    {
        if ($denied = RequireMasterPin::verify($request)) {
            SchemaAudit::record($request, self::CATEGORY, 'pin_failed', 'Device not added: master password missing or wrong', [], ActivityLogger::WARNING);

            return $denied;
        }
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'token' => ['required', 'string', 'min:20', 'max:4096', 'regex:/^\S+$/'],
            'label' => ['nullable', 'string', 'max:80'],
        ]);
        $fail = fn (string $m) => response()->json(['ok' => false, 'message' => $m], 422);

        $fcm = new \App\Support\Push\FcmProvider;
        if (PushSettings::provider() !== 'fcm' || ! $fcm->isConfigured()) {
            return $fail('Select Google FCM as the active service (and save its setup) before adding a device token.');
        }
        $user = \App\Models\User::query()->where('is_active', true)->find($data['user_id']);
        if (! $user) {
            return $fail('Choose an active user.');
        }
        if ($why = $fcm->validateToken($data['token'])) {
            SchemaAudit::record($request, self::CATEGORY, 'device_add_failed', 'A device token was rejected by Google', ['user_id' => $user->id, 'token_tail' => substr($data['token'], -6)], ActivityLogger::WARNING);

            return $fail($why);
        }

        $hash = PushDevice::hashEndpoint($data['token']);
        $device = PushDevice::query()->where('endpoint_hash', $hash)->first() ?? new PushDevice;
        $device->fill([
            'user_id' => $user->id, 'company_id' => $user->current_company_id, 'provider' => 'fcm', 'endpoint_hash' => $hash, 'endpoint' => $data['token'],
            'p256dh' => null, 'auth' => null, 'user_agent' => 'Added by administrator', 'ip' => $request->ip(), 'failed_count' => 0,
            'label' => trim((string) ($data['label'] ?? '')) ?: 'Phone (added manually)',
        ])->save();
        SchemaAudit::record($request, self::CATEGORY, 'device_added_manually', 'Push device added by an administrator', ['device_id' => $device->id, 'user_id' => $user->id, 'label' => (string) $device->label, 'token_tail' => substr($data['token'], -6)], ActivityLogger::INFO);

        return response()->json(['ok' => true, 'message' => 'Device added for '.$user->name.'.', 'devices' => self::deviceList()]);
    }

    public function destroyDevice(Request $request, int $id)
    {
        $device = PushDevice::findOrFail($id);
        $device->delete();
        SchemaAudit::record($request, self::CATEGORY, 'device_removed', 'Push device removed by an administrator', ['device_id' => $id, 'user_id' => $device->user_id, 'label' => (string) $device->label], ActivityLogger::INFO);

        return response()->json(['ok' => true, 'devices' => self::deviceList()]);
    }

    /**
     * Test button. Sends right now (no queue) and reports each device's answer.
     * device_id = that one device (any user's, e.g. a phone from the list); otherwise every device of the signed-in admin.
     * Works as soon as the keys exist, even while the master switch is still off.
     */
    public function test(Request $request)
    {
        $data = $request->validate(['device_id' => ['nullable', 'integer'], 'level' => ['nullable', 'in:critical,high,normal']]);
        $provider = PushProviders::get(PushSettings::provider());
        if (! $provider?->isConfigured()) {
            return response()->json(['ok' => false, 'message' => 'Generate the keys first.'], 422);
        }
        $q = PushDevice::query()->where('provider', $provider->key());
        $q = ! empty($data['device_id']) ? $q->where('id', $data['device_id']) : $q->where('user_id', $request->user()->id);
        $devices = $q->get();
        if ($devices->isEmpty()) {
            return response()->json(['ok' => false, 'message' => ! empty($data['device_id']) ? 'That device no longer exists.' : 'You have no device yet. Use "Enable on this device" first.'], 422);
        }

        $ok = 0;
        $errors = [];
        $lv = $data['level'] ?? null;
        foreach ($devices as $d) {
            $r = \App\Support\PushNotifier::sendNow($d, ['title' => 'Test notification'.($lv ? ' ('.$lv.')' : ''), 'body' => 'Push notifications work on this device ('.($d->label ?: 'device').').', 'url' => '/settings/push', 'tag' => 'test'] + ($lv ? ['level' => $lv, 'sound' => PushSettings::soundForLevel($lv)] : []));
            $r['ok'] ? $ok++ : $errors[] = ($d->label ?: 'Device').': '.($r['error'] ?: 'not delivered');
        }
        SchemaAudit::record($request, self::CATEGORY, 'test_sent', "Push test sent to {$devices->count()} device(s): {$ok} delivered", ['delivered' => $ok, 'failed' => count($errors)], ActivityLogger::INFO);

        return response()->json([
            'ok' => $errors === [],
            'message' => $errors === [] ? "Test delivered to {$ok} device(s). It should appear now." : "Delivered {$ok}, failed ".count($errors).': '.implode(' | ', $errors),
            'devices' => self::deviceList(),
        ]);
    }

    /**
     * Custom notification: the admin writes the title, message and link and picks who gets it
     * (everyone with a device, chosen roles, or chosen users). Needs notifications switched on; ignores the event switches.
     * Up to 25 devices are sent right now and reported; more are queued (a queue worker must run).
     */
    public function send(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:300'],
            'url' => ['nullable', 'string', 'max:300', 'regex:/^(\/(?!\/)|https:\/\/)\S*$/i'],
            'audience' => ['required', 'in:all,roles,users'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', 'max:100'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['integer'],
        ], ['url.regex' => 'The link must start with / (a page of this app) or https://.']);

        $provider = PushProviders::get(PushSettings::provider());
        if (! PushSettings::enabled() || ! $provider?->isConfigured()) {
            return response()->json(['ok' => false, 'message' => 'Switch "Send push notifications" on and save first.'], 422);
        }
        if ($data['audience'] === 'roles' && empty($data['roles'])) {
            return response()->json(['ok' => false, 'message' => 'Choose at least one role.'], 422);
        }
        if ($data['audience'] === 'users' && empty($data['user_ids'])) {
            return response()->json(['ok' => false, 'message' => 'Choose at least one user.'], 422);
        }

        $users = \App\Models\User::query()->where('is_active', true)
            ->when($data['audience'] === 'roles', fn ($q) => $q->whereIn('role', $data['roles']))
            ->when($data['audience'] === 'users', fn ($q) => $q->whereIn('id', $data['user_ids']))
            ->pluck('id');
        $devices = PushDevice::query()->where('provider', $provider->key())->whereIn('user_id', $users)->get();
        try {
            \Modules\Settings\Models\AppNotification::addFor($users, 'custom', trim($data['title']), trim($data['body']), trim((string) ($data['url'] ?? '')) ?: '/');
        } catch (\Throwable $e) {
            report($e); // the bell inbox is optional: the push to devices below must still go out
        }
        if ($devices->isEmpty()) {
            $row = $this->logBroadcast($request, $data, $users->count(), 0, 0, 0, false, $provider->key(), null);

            return response()->json(['ok' => true, 'message' => 'Added to the bell of '.$users->count().' user(s). None of them has a device with push on, so nothing was pushed.', 'devices' => self::deviceList(), 'broadcast' => $row]);
        }

        $message = ['title' => trim($data['title']), 'body' => trim($data['body']), 'url' => trim((string) ($data['url'] ?? '')) ?: '/', 'tag' => 'custom'];
        $ok = 0;
        $errors = [];
        if ($devices->count() <= 25) {
            foreach ($devices as $d) {
                $r = \App\Support\PushNotifier::sendNow($d, $message);
                $r['ok'] ? $ok++ : $errors[] = ($d->label ?: 'Device').': '.($r['error'] ?: 'not delivered');
            }
            $text = $errors === [] ? "Sent to {$ok} device(s)." : "Delivered {$ok}, failed ".count($errors).': '.implode(' | ', $errors);
        } else {
            foreach ($devices as $d) {
                \App\Jobs\SendPushJob::dispatch($d->id, $message);
            }
            $text = "Queued for {$devices->count()} devices. They go out as the queue worker runs.";
        }
        SchemaAudit::record($request, self::CATEGORY, 'custom_sent', 'Custom notification sent: "'.$message['title'].'" to '.$devices->count().' device(s) ('.$data['audience'].')', [
            'audience' => $data['audience'], 'devices' => $devices->count(), 'delivered' => $ok, 'failed' => count($errors), 'url' => $message['url'],
        ], ActivityLogger::WARNING);

        $row = $this->logBroadcast($request, $data, $users->count(), $devices->count(), $ok, count($errors), $devices->count() > 25, $provider->key(), $errors === [] ? null : implode("\n", $errors));

        return response()->json(['ok' => $errors === [], 'message' => $text, 'devices' => self::deviceList(), 'broadcast' => $row]);
    }

    /** Remember a sent custom notification (never blocks the send). @return array<string, mixed>|null */
    private function logBroadcast(Request $request, array $data, int $users, int $devices, int $ok, int $failed, bool $queued, string $provider, ?string $error): ?array
    {
        try {
            $u = $request->user();
            $row = PushBroadcast::create([
                'title' => trim($data['title']), 'body' => trim($data['body']), 'url' => trim((string) ($data['url'] ?? '')) ?: null,
                'audience' => $data['audience'], 'roles' => $data['audience'] === 'roles' ? array_values($data['roles'] ?? []) : null, 'user_ids' => $data['audience'] === 'users' ? array_values(array_map('intval', $data['user_ids'] ?? [])) : null,
                'recipients_count' => $users, 'devices_count' => $devices, 'delivered' => $ok, 'failed' => $failed, 'queued' => $queued, 'provider' => $provider,
                'error' => $error !== null ? mb_substr($error, 0, 1000) : null, 'sent_by' => $u?->id, 'sent_by_name' => mb_substr((string) ($u?->name ?? $u?->username ?? ''), 0, 120), 'created_at' => now(),
            ]);

            return $this->broadcastItem($row, $this->nameMaps([$row]));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @param iterable<PushBroadcast> $rows @return array{roles: array<string,string>, users: array<int,string>} slug => "Name · Company", id => name */
    private function nameMaps(iterable $rows): array
    {
        $slugs = [];
        $ids = [];
        foreach ($rows as $r) {
            $slugs = array_merge($slugs, (array) $r->roles);
            $ids = array_merge($ids, (array) $r->user_ids);
        }
        $roles = $slugs ? collect(PushSettings::allRoles())->whereIn('slug', array_unique($slugs))->mapWithKeys(fn ($r) => [$r['slug'] => $r['name'].' · '.$r['company']])->all() : [];
        $users = $ids ? \App\Models\User::query()->whereIn('id', array_unique($ids))->pluck('name', 'id')->all() : [];

        return ['roles' => $roles, 'users' => $users];
    }

    /** @param array{roles: array<string,string>, users: array<int,string>} $maps */
    private function broadcastItem(PushBroadcast $r, array $maps): array
    {
        $roles = (array) $r->roles;
        $ids = (array) $r->user_ids;
        $names = $r->audience === 'roles' ? array_map(fn ($s) => $maps['roles'][$s] ?? $s, $roles) : array_map(fn ($i) => $maps['users'][$i] ?? "User #{$i}", $ids);
        $total = $r->audience === 'roles' ? count($roles) : count($ids);

        return [
            'id' => $r->id, 'title' => $r->title, 'body' => $r->body, 'url' => $r->url, 'audience' => $r->audience,
            'audience_label' => PushBroadcast::audienceLabel($r->audience, $names, $total), 'audience_names' => $names,
            'roles' => $roles, 'user_ids' => $ids,
            'recipients' => (int) $r->recipients_count, 'devices' => (int) $r->devices_count, 'delivered' => (int) $r->delivered, 'failed' => (int) $r->failed, 'queued' => (bool) $r->queued,
            'provider' => $r->provider, 'error' => $r->error, 'by' => $r->sent_by_name ?: '—', 'at' => $r->created_at?->toIso8601String(),
        ];
    }

    /** The list of sent custom notifications: search, audience, dates, pages (10 by default). */
    public function broadcasts(Request $request)
    {
        $per = (int) $request->query('per_page', 10);
        $per = in_array($per, [10, 25, 50], true) ? $per : 10;
        $q = PushBroadcast::query();
        $audience = (string) $request->query('audience', '');
        if (in_array($audience, ['all', 'roles', 'users'], true)) {
            $q->where('audience', $audience);
        }
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($search, 0, 80)).'%';
            $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('body', 'like', $like));
        }
        foreach (['date_from' => ['>=', '00:00:00'], 'date_to' => ['<=', '23:59:59']] as $k => [$op, $time]) {
            $d = (string) $request->query($k, '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $q->where('created_at', $op, "{$d} {$time}");
            }
        }
        $page = $q->orderByDesc('id')->paginate($per);
        $maps = $this->nameMaps($page->getCollection());

        return response()->json([
            'items' => $page->getCollection()->map(fn ($r) => $this->broadcastItem($r, $maps))->values()->all(),
            'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $per,
        ])->header('Cache-Control', 'no-store');
    }

    /** @return list<array<string, mixed>> */
    public static function deviceList(): array
    {
        return PushDevice::query()->with('user:id,name,role')->orderByDesc('last_used_at')->orderByDesc('id')->limit(500)->get()
            ->map(fn (PushDevice $d) => [
                'id' => $d->id, 'user_id' => $d->user_id, 'user' => $d->user?->name ?? '(deleted user)', 'role' => $d->user?->role, 'label' => $d->label ?: 'Device', 'provider' => $d->provider,
                'ip' => $d->ip, 'last_used_at' => $d->last_used_at?->toIso8601String(), 'created_at' => $d->created_at?->toIso8601String(), 'failed' => (int) $d->failed_count,
            ])->all();
    }
}
