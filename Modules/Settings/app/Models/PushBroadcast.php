<?php

namespace Modules\Settings\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\UsesCentralConnection;

/** A custom notification that an administrator sent (Settings > Notifications > Send). */
class PushBroadcast extends Model
{
    use UsesCentralConnection;

    public $timestamps = false;

    protected $table = 'push_broadcasts';

    protected $fillable = ['title', 'body', 'url', 'audience', 'roles', 'user_ids', 'recipients_count', 'devices_count', 'delivered', 'failed', 'queued', 'provider', 'error', 'sent_by', 'sent_by_name', 'created_at'];

    protected function casts(): array
    {
        return ['roles' => 'array', 'user_ids' => 'array', 'queued' => 'boolean', 'created_at' => 'datetime'];
    }

    /**
     * "Everyone", "2 roles: Admin · CTP, Developer" or "3 users: Ram, Sita, Hari": names are shown up to $max, the rest as "+N more".
     *
     * @param  list<string>  $names  already resolved role / user names
     */
    public static function audienceLabel(string $audience, array $names, int $total, int $max = 4): string
    {
        if ($audience === 'all') {
            return 'Everyone';
        }
        $noun = $audience === 'roles' ? 'role' : 'user';
        $shown = array_slice($names, 0, $max);
        $more = max(0, $total - count($shown));

        return $total.' '.$noun.($total === 1 ? '' : 's').($shown ? ': '.implode(', ', $shown).($more ? " +{$more} more" : '') : '');
    }
}
