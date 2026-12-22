<?php

namespace Modules\Settings\Services;

use App\Support\OpsAlerts;
use App\Support\PushNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\ActivityLog;
use Modules\Core\Services\ActivityLogger;

/**
 * Audit trail for the sensitive "Migrations & schema" page: who switched migrations on, who created which
 * schema-change file, who ran which migration and with which SQL. Entries go to the activity log
 * (categories "migration" and "schema", visible on Activity Logs with the user and IP).
 * Writing the audit never breaks the action itself: a failure is only reported to the Laravel log.
 */
class SchemaAudit
{
    public const MIGRATION = 'migration';

    public const SCHEMA = 'schema';

    /** Killing a MySQL process from System Monitor > Database. */
    public const DATABASE = 'database';

    /** Long text (SQL, command output) is cut so one entry cannot bloat the table. */
    public const MAX_SQL = 8000;

    public const MAX_OUTPUT = 4000;

    public static function record(Request $request, string $category, string $event, string $message, array $context = [], string $level = ActivityLogger::WARNING): void
    {
        try {
            $user = $request->user();
            // The two text fields that can get big have their own limits; any other string is cut at 2000.
            $limits = ['sql' => self::MAX_SQL, 'output' => self::MAX_OUTPUT];
            foreach ($context as $key => $value) {
                if (is_string($value)) {
                    $context[$key] = self::cut($value, $limits[$key] ?? 2000);
                }
            }
            $context += [
                'event' => $event,
                'user' => $user?->username,
                'ip' => $request->ip(),
                'env' => config('app.env'),
                'database' => self::database(),
            ];

            app(ActivityLogger::class)->log($level, $message, $category, $context, $user?->id !== null ? (string) $user->id : null);
            self::pushIfDatabaseChange($event, $message, $context);
        } catch (\Throwable $e) {
            Log::error('Schema audit failed: '.$e->getMessage());
        }
    }

    /** Audit events that mean the database really changed (or a change failed): they also raise the "Database changes" notification. */
    private const PUSH_EVENTS = [
        'table_drop', 'table_truncate', 'table_delete', 'table_rename', 'table_options', 'table_column_drop', 'table_column_change',
        'rows_deleted', 'process_killed', 'process_kill_failed',
    ];

    private static function pushIfDatabaseChange(string $event, string $message, array $context): void
    {
        try {
            // A migration run only counts when it did not succeed (a good run is already shown in the Activity Log).
            if (in_array($event, ['restore_started', 'restore_done', 'restore_failed'], true)) {
                OpsAlerts::restore($event, self::cut($message, 280));

                return;
            }
            $failedRun = $event === 'run_finished' && ($context['ok'] ?? true) === false;
            if (! in_array($event, self::PUSH_EVENTS, true) && ! $failedRun) {
                return;
            }
            $by = $context['user'] ?? null;
            PushNotifier::notify('db_changes', null, $failedRun ? 'Migration run failed' : 'Database changed', self::cut($message, 300).($by ? " (by {$by})" : ''), $failedRun ? '/logs?category=migration' : '/logs?category=schema');
        } catch (\Throwable) {
        }
    }

    /** Text capped to $max characters with a visible marker. */
    public static function cut(string $text, int $max = 2000): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max)."\n… (truncated)" : $text;
    }

    private static function database(): ?string
    {
        try {
            return DB::connection()->getDatabaseName();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Schema / migration entries plus the database actions that changed something (backup, restore, delete, edit, export; not plain reads). */
    private static function scope($q)
    {
        return $q->where(fn ($w) => $w->whereIn('category', [self::MIGRATION, self::SCHEMA])
            ->orWhere(fn ($d) => $d->where('category', self::DATABASE)->whereIn('level', [ActivityLogger::WARNING, ActivityLogger::ERROR])));
    }

    /** One page of the schema / migration entries (newest first) for the "Recent activity" table. */
    public static function page(int $page = 1, int $per = 10): array
    {
        $per = in_array($per, [10, 25, 50], true) ? $per : 10;
        $base = self::scope(ActivityLog::query());
        $total = (clone $base)->count();
        $pages = max(1, (int) ceil($total / $per));
        $page = min(max(1, $page), $pages);

        $rows = $base->orderByDesc('created_at')->orderByDesc('id')->forPage($page, $per)->get();

        return ['rows' => self::shape($rows), 'page' => $page, 'pages' => $pages, 'total' => $total, 'per' => $per, 'tz' => (string) config('app.timezone')];
    }

    /**
     * Latest schema / migration entries for the "Recent activity" table.
     *
     * @return list<array{id:int,created_at:string,level:string,category:string,user:?string,message:string}>
     */
    public static function recent(int $limit = 25): array
    {
        $rows = self::scope(ActivityLog::query())
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();

        return self::shape($rows);
    }

    private static function shape($rows): array
    {
        $names = DB::table('users')->whereIn('id', $rows->pluck('user_id')->filter()->unique())->pluck('name', 'id');

        return $rows->map(fn ($l) => [
            'id' => $l->id,
            'created_at' => (string) $l->created_at,
            'level' => $l->level,
            'category' => $l->category,
            'user' => $l->user_id ? ($names[$l->user_id] ?? 'User #'.$l->user_id) : null,
            'message' => self::cut((string) $l->message, 300),
        ])->values()->all();
    }
}
