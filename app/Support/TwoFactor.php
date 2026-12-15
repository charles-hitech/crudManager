<?php

namespace App\Support;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Two-factor (TOTP) helpers: secret + QR code, code check (a code works once), recovery codes.
 * The secret and recovery codes live encrypted on the user row (see App\Models\User casts).
 */
class TwoFactor
{
    public const RECOVERY_COUNT = 8;

    public static function newSecret(): string
    {
        return Totp::generateSecret(32);
    }

    /** The otpauth:// link authenticator apps read from the QR code. */
    public static function otpUrl(User $user, string $secret): string
    {
        return Totp::url((string) config('app.name', 'App'), $user->email, $secret);
    }

    /** QR code as an inline SVG image (data URI), so no image library is needed. */
    public static function qrDataUri(string $text): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))->writeString($text);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** True when $code is the current six-digit code. The same code is refused a second time (replay). */
    public static function verify(User $user, string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen((string) $code) !== 6) {
            return false;
        }

        $key = 'two_factor_last_step_'.$user->id;
        // The last accepted time step (0 when none).
        $step = Totp::verify($secret, $code, (int) Cache::get($key, 0), 1);
        if ($step === null) {
            return false;
        }
        Cache::put($key, $step, now()->addMinutes(5));

        return true;
    }

    /** @return list<string> */
    public static function newRecoveryCodes(): array
    {
        return array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, self::RECOVERY_COUNT));
    }

    /** Use up one recovery code. Returns true (and removes it) when it matches. */
    public static function consumeRecoveryCode(User $user, string $input): bool
    {
        $input = Str::lower(trim($input));
        $codes = (array) ($user->two_factor_recovery_codes ?? []);

        foreach ($codes as $i => $code) {
            if (hash_equals((string) $code, $input)) {
                unset($codes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->saveQuietly();

                return true;
            }
        }

        return false;
    }

    /** A six-digit TOTP code OR an unused recovery code. */
    public static function check(User $user, string $input): bool
    {
        $input = trim($input);
        if ($input === '' || ! $user->hasTwoFactor()) {
            return false;
        }

        return self::verify($user, (string) $user->two_factor_secret, $input) || self::consumeRecoveryCode($user, $input);
    }
}
