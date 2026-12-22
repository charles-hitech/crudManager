<?php

namespace App\Support;

use App\Jobs\SendPushJob;
use App\Models\User;
use App\Support\Push\PushProviders;
use Illuminate\Support\Collection;
use Modules\Company\Services\CurrentCompany;
use Modules\Settings\Models\AppNotification;
use Modules\Settings\Models\PushDevice;

/**
 * One place that raises a push notification. Never throws (an alert must never break a sync or a cron job).
 * Nothing is sent while push is switched off, the event is off, or the provider is not set up.
 */
final class PushNotifier
{
    /** Up to this many devices are pushed immediately; more go through the queue. */
    public const SEND_NOW_MAX = 10;

    /**
     * @param  string  $event  key of PushSettings::EVENTS
     * @param  int|null  $companyId  only users who may use that company get it; null = every eligible user
     * @param  string|null  $level  critical|high|normal for this one alert (e.g. an attack that escalates); null = the event's own level
     */
    public static function notify(string $event, ?int $companyId, string $title, string $body, string $url = '/', ?string $level = null): int
    {
        try {
            if (! PushSettings::eventOn($event)) {
                return 0;
            }
            // The bell inbox fills whenever the event is on (it needs no device and no keys).
            $users = self::recipients($companyId, $event);
            try {
                AppNotification::addFor($users->keys(), $event, $title, $body, $url);
            } catch (\Throwable $e) {
                report($e); // e.g. the inbox table is not migrated yet: the device pushes below must still go out
            }

            // Pushes to devices also need the master switch and the keys.
            if (! PushSettings::enabled()) {
                return 0;
            }
            $provider = PushProviders::get(PushSettings::provider());
            if (! $provider || ! $provider->isConfigured()) {
                return 0;
            }

            $lv = isset(PushSettings::LEVELS[(string) $level]) ? (string) $level : null;
            $devices = self::devices($provider->key(), $companyId, $event);
            // Few devices: send right now, so the alert does not wait for a queue worker (QUEUE_CONNECTION=database needs one running).
            // Many devices: queue them, so a slow push service cannot hold up a sync or a request.
            $now = count($devices) <= self::SEND_NOW_MAX;
            $count = 0;
            foreach ($devices as $device) {
                $message = ['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $event, 'sound' => $lv ? PushSettings::soundForLevel($lv) : PushSettings::soundFor($event), 'level' => $lv ?: PushSettings::levelOf($event)];
                $message['sound_url'] = PushSettings::soundUrls()[$message['sound']] ?? ''; // lets an open page (even signed out) play an uploaded file
                if ($device->signed_out_at) {
                    // The user signed out here but kept alerts on: no details on a lock screen / shared PC, the click opens sign in.
                    $message['title'] = 'New alert';
                    $message['body'] = 'Sign in to view the details.';
                    $message['url'] = '/login';
                }
                try {
                    $now ? SendPushJob::dispatchSync($device->id, $message) : SendPushJob::dispatch($device->id, $message);
                } catch (\Throwable $e) {
                    report($e); // one bad device must not stop the others

                    continue;
                }
                $count++;
            }

            return $count;
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Send one message to one device right now (the Test buttons: the answer is shown at once, no queue worker needed).
     * A dead device is removed, like in the queued job.
     *
     * @return array{ok: bool, status: string, error: ?string}
     */
    public static function sendNow(PushDevice $device, array $message): array
    {
        $provider = PushProviders::get($device->provider);
        if (! $provider || ! $provider->isConfigured()) {
            return ['ok' => false, 'status' => 'retry', 'error' => 'The keys are not set up.'];
        }
        $status = $provider->send($device, $message);
        if ($status === 'ok') {
            $device->forceFill(['failed_count' => 0, 'last_used_at' => now()])->save();
        } elseif ($status === 'gone') {
            $device->delete();
        }

        return ['ok' => $status === 'ok', 'status' => $status, 'error' => $status === 'gone' ? 'This device is no longer subscribed and was removed. Switch notifications on again on it.' : $provider->lastError()];
    }

    /**
     * Active users the event goes to: its recipient set (everyone / roles / chosen users, see PushSettings::recipientSet),
     * and for a company event only those who may use that company (null company = no company filter).
     *
     * @return Collection<int, User> keyed by id
     */
    public static function recipients(?int $companyId, ?string $event = null)
    {
        $set = PushSettings::recipientSet($event);
        if (! $set['everyone'] && $set['roles'] === [] && $set['users'] === []) {
            return collect();
        }
        $cc = app(CurrentCompany::class);

        return User::query()->where('is_active', true)
            ->when(! $set['everyone'], fn ($q) => $q->where(fn ($w) => $w->whereIn('role', $set['roles'])->orWhereIn('id', $set['users'])))
            ->get()->keyBy('id')
            ->filter(fn (User $u) => $companyId === null || $cc->canUse($companyId, $u));
    }

    /** Devices of those recipients. @return iterable<PushDevice> */
    public static function devices(string $provider, ?int $companyId, ?string $event = null)
    {
        $users = self::recipients($companyId, $event);
        if ($users->isEmpty()) {
            return [];
        }

        return PushDevice::query()->where('provider', $provider)->whereIn('user_id', $users->keys())
            // A device kept after sign out stops after PushDevice::SIGNED_OUT_DAYS (an abandoned shared PC must not receive alerts forever).
            ->where(fn ($q) => $q->whereNull('signed_out_at')->orWhere('signed_out_at', '>=', now()->subDays(PushDevice::SIGNED_OUT_DAYS)))
            ->get()->values();
    }
}
