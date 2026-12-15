<?php

namespace Modules\Settings\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\UsesCentralConnection;

/** One browser / phone a user switched push notifications on for (a Web Push subscription). */
class PushDevice extends Model
{
    use UsesCentralConnection;

    protected $table = 'push_devices';

    protected $fillable = ['user_id', 'company_id', 'provider', 'endpoint_hash', 'endpoint', 'p256dh', 'auth', 'label', 'user_agent', 'ip', 'last_used_at', 'failed_count', 'signed_out_at'];

    /** A device kept after sign out stops getting alerts this many days after the sign out. */
    public const SIGNED_OUT_DAYS = 30;

    protected $hidden = ['p256dh', 'auth', 'endpoint', 'endpoint_hash'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'signed_out_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function hashEndpoint(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /** Short readable name from a User-Agent, e.g. "Chrome on Android". */
    public static function labelFromAgent(?string $ua): string
    {
        $ua = (string) $ua;
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'device',
        };

        return "{$browser} on {$os}";
    }
}
