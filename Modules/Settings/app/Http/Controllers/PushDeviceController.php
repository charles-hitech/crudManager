<?php

namespace Modules\Settings\Http\Controllers;

use App\Support\Push\PushProviders;
use App\Support\PushNotifier;
use App\Support\PushSettings;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\PushDevice;
use Modules\Settings\Services\SchemaAudit;

/**
 * "My devices": any signed-in user whose role is allowed in Settings > Notifications switches push on or off for their own
 * browser / phone, renames it, removes it and sends themselves a test. Nobody can touch another user's device here.
 */
class PushDeviceController extends Controller
{
    private function allowed(Request $request): bool
    {
        $u = $request->user();

        return $u && PushSettings::enabled() && PushSettings::includesAny($u)
            && (bool) PushProviders::get(PushSettings::provider())?->isConfigured();
    }

    /** What the browser needs: is push on for this user, the public key, and the user's devices. Never a private key. */
    public function config(Request $request)
    {
        $u = $request->user();
        $allowed = $this->allowed($request);

        return response()->json([
            'allowed' => $allowed,
            'provider' => PushSettings::provider(),
            'public_key' => $allowed && PushSettings::provider() === 'webpush' ? PushSettings::publicKey() : null,
            'fcm' => $allowed && PushSettings::provider() === 'fcm' ? PushSettings::fcmWeb() : null,
            'devices' => $u ? PushDevice::query()->where('user_id', $u->id)->orderBy('id')->get()
                ->map(fn ($d) => ['id' => $d->id, 'label' => $d->label ?: 'Device', 'last_used_at' => $d->last_used_at?->toIso8601String(), 'created_at' => $d->created_at?->toIso8601String(), 'signed_out' => $d->signed_out_at !== null, 'hash' => $d->endpoint_hash ? substr($d->endpoint_hash, 0, 64) : null])->all() : [],
        ])->header('Cache-Control', 'no-store');
    }

    public function subscribe(Request $request)
    {
        abort_unless($this->allowed($request), 403);
        $fcm = PushSettings::provider() === 'fcm';
        $data = $fcm
            ? $request->validate(['token' => ['required', 'string', 'min:20', 'max:4096'], 'label' => ['nullable', 'string', 'max:120']])
            : $request->validate([
                'endpoint' => ['required', 'string', 'max:2000', 'regex:/^https:\/\//i'],
                'keys.p256dh' => ['required', 'string', 'max:255'],
                'keys.auth' => ['required', 'string', 'max:255'],
                'label' => ['nullable', 'string', 'max:120'],
            ]);
        // An FCM device is saved by its token (kept in `endpoint`); it has no Web Push keys.
        if ($fcm) {
            $data['endpoint'] = $data['token'];
            $data['keys'] = ['p256dh' => null, 'auth' => null];
        }
        $u = $request->user();
        $hash = PushDevice::hashEndpoint($data['endpoint']);
        $ua = mb_substr((string) $request->userAgent(), 0, 255);

        $device = PushDevice::query()->where('endpoint_hash', $hash)->first() ?? new PushDevice;
        $new = ! $device->exists;
        $device->fill([
            'user_id' => $u->id, 'company_id' => $u->current_company_id, 'provider' => PushSettings::provider(), 'endpoint_hash' => $hash, 'endpoint' => $data['endpoint'],
            'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth'], 'user_agent' => $ua, 'ip' => $request->ip(), 'failed_count' => 0,
            'signed_out_at' => null, // signing in again re-links the device to whoever is signed in now
        ]);
        if ($new || ! $device->label) {
            $device->label = trim((string) ($data['label'] ?? '')) ?: PushDevice::labelFromAgent($ua);
        }
        $device->save();

        if ($new) {
            SchemaAudit::record($request, 'push', 'device_added', 'Push notifications switched on for a device', ['label' => $device->label], ActivityLogger::INFO);
        }

        return response()->json(['ok' => true, 'id' => $device->id, 'label' => $device->label]);
    }

    /**
     * Sign out but keep this device: it stays subscribed and gets generic alerts (no details) until the user signs in again
     * or SIGNED_OUT_DAYS pass. Own device only.
     */
    public function signedOut(Request $request)
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:4096']]);
        $n = PushDevice::query()->where('user_id', $request->user()->id)
            ->where('endpoint_hash', PushDevice::hashEndpoint($data['endpoint']))
            ->update(['signed_out_at' => now()]);
        if ($n) {
            SchemaAudit::record($request, 'push', 'device_signed_out', 'Device kept for alerts after sign out', [], ActivityLogger::INFO);
        }

        return response()->json(['ok' => true, 'marked' => $n]);
    }

    /** Remove a device by id, or the one with this endpoint (used on logout / "turn off here"). Own devices only. */
    public function unsubscribe(Request $request)
    {
        $data = $request->validate(['id' => ['nullable', 'integer'], 'endpoint' => ['nullable', 'string', 'max:4096']]);
        $q = PushDevice::query()->where('user_id', $request->user()->id);
        if (! empty($data['id'])) {
            $q->where('id', $data['id']);
        } elseif (! empty($data['endpoint'])) {
            $q->where('endpoint_hash', PushDevice::hashEndpoint($data['endpoint']));
        } else {
            abort(422);
        }
        $n = $q->delete();
        if ($n) {
            SchemaAudit::record($request, 'push', 'device_removed', 'Push notifications switched off for a device', [], ActivityLogger::INFO);
        }

        return response()->json(['ok' => true, 'removed' => $n]);
    }

    public function rename(Request $request, int $id)
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:120']]);
        $device = PushDevice::query()->where('user_id', $request->user()->id)->findOrFail($id);
        $device->update(['label' => trim($data['label'])]);

        return response()->json(['ok' => true]);
    }

    public function test(Request $request)
    {
        abort_unless($this->allowed($request), 403);
        $devices = PushDevice::query()->where('user_id', $request->user()->id)->get();
        $ok = 0;
        $errors = [];
        foreach ($devices as $d) {
            $r = PushNotifier::sendNow($d, ['title' => 'Test notification', 'body' => 'Push notifications work on this device ('.($d->label ?: 'device').').', 'url' => '/', 'tag' => 'test']);
            $r['ok'] ? $ok++ : $errors[] = ($d->label ?: 'Device').': '.($r['error'] ?: 'not delivered');
        }
        if ($devices->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'No device yet: switch notifications on for this device first.']);
        }

        return response()->json(['ok' => $errors === [], 'message' => $errors === [] ? "Test delivered to {$ok} device(s)." : "Delivered {$ok}, failed ".count($errors).': '.implode(' | ', $errors)]);
    }
}
