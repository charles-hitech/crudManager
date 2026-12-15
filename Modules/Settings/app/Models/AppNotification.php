<?php

namespace Modules\Settings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\UsesCentralConnection;

/** One entry in a user's bell inbox. */
class AppNotification extends Model
{
    use SoftDeletes;
    use UsesCentralConnection;

    public $timestamps = false;

    protected $table = 'app_notifications';

    protected $fillable = ['user_id', 'event', 'title', 'body', 'url', 'read_at', 'created_at', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'created_at' => 'datetime', 'deleted_at' => 'datetime'];
    }

    /** Keep the table small: drop entries older than 30 days (at most once an hour). */
    public static function prune(): void
    {
        if (\Illuminate\Support\Facades\Cache::add('inbox.pruned', 1, 3600)) {
            static::withTrashed()->where('created_at', '<', now()->subDays(30))->forceDelete();
        }
    }

    /** @param iterable<int> $userIds */
    public static function addFor(iterable $userIds, ?string $event, string $title, string $body, string $url): int
    {
        $rows = [];
        foreach ($userIds as $id) {
            $rows[] = ['user_id' => (int) $id, 'event' => $event, 'title' => mb_substr($title, 0, 120), 'body' => mb_substr($body, 0, 400), 'url' => mb_substr($url, 0, 300), 'created_at' => now()];
        }
        if ($rows) {
            static::query()->insert($rows);
            static::prune();
            \App\Support\Realtime::notification(array_column($rows, 'user_id')); // the bell updates at once (never throws)
        }

        return count($rows);
    }
}
