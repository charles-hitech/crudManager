<?php

namespace App\Support\Push;

use Modules\Settings\Models\PushDevice;

/**
 * One push service (Web Push now; FCM, Pushy, OneSignal later). Add a class + one line in PushProviders::all().
 */
interface PushProvider
{
    /** Stable id stored in push_devices.provider and in the settings. */
    public function key(): string;

    public function label(): string;

    /** Short help text shown on the provider card. */
    public function description(): string;

    /** Has everything it needs (keys...) to send? */
    public function isConfigured(): bool;

    /**
     * Send one message to one device.
     *
     * @param  array{title: string, body: string, url: string, tag?: string}  $message
     * @return 'ok'|'gone'|'retry' gone = the device is dead and must be removed
     */
    public function send(PushDevice $device, array $message): string;

    /** Why the last send() was not 'ok' (for the test button), or null. */
    public function lastError(): ?string;
}
