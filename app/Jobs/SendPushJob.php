<?php

namespace App\Jobs;

use App\Support\Push\PushProviders;
use App\Support\PushSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Settings\Models\PushDevice;

/** Sends one push to one device. A dead device (gone) is deleted; repeated failures disable it. */
class SendPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public const MAX_FAILURES = 5;

    /** @param array{title: string, body: string, url: string, tag?: string} $message */
    public function __construct(public int $deviceId, public array $message) {}

    public function handle(): void
    {
        $device = PushDevice::find($this->deviceId);
        $provider = $device ? PushProviders::get($device->provider) : null;
        if (! $device || ! $provider || ! PushSettings::enabled()) {
            return;
        }

        $result = $provider->send($device, $this->message);

        if ($result === 'gone') {
            $device->delete();
        } elseif ($result === 'retry') {
            $device->increment('failed_count');
            if ($device->failed_count >= self::MAX_FAILURES) {
                $device->delete();
            }
        } else {
            $device->forceFill(['failed_count' => 0, 'last_used_at' => now()])->save();
        }
    }
}
