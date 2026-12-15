<?php

namespace App\Support\Push;

/** The push services the app knows. "available" ones can be switched on in Settings > Notifications. */
final class PushProviders
{
    /** @return array<string, PushProvider> */
    public static function all(): array
    {
        $list = [new WebPushProvider, new FcmProvider];

        return collect($list)->keyBy(fn (PushProvider $p) => $p->key())->all();
    }

    public static function get(?string $key): ?PushProvider
    {
        return self::all()[$key ?? ''] ?? null;
    }

    /** Services planned but not built yet: shown as "Coming soon" cards. */
    public static function planned(): array
    {
        return [
            ['key' => 'onesignal', 'label' => 'OneSignal', 'description' => 'Hosted push with a dashboard and segments. Free tier.'],
            ['key' => 'pushy', 'label' => 'Pushy', 'description' => 'Push for apps and web that does not depend on Google. Free tier.'],
        ];
    }
}
