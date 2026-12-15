<?php

namespace Modules\SyncCore\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\BelongsToCompany;
use Modules\Core\Traits\BelongsToMode;
use Modules\Core\Traits\HasUserstamps;

class SyncLog extends Model
{
    use BelongsToCompany;
    use BelongsToMode;
    use HasUserstamps;
    use SoftDeletes;

    protected $table = 'sync_log';

    public $timestamps = false;

    protected $fillable = [
        'mode',
        'direction',
        'entity_type',
        'erply_entity_id',
        'status',
        'error_message',
        'request_data',
        'response_data',
        'retry_count',
        'synced_at',
    ];

    protected $casts = [
        'request_data' => 'array',
        'response_data' => 'array',
        'synced_at' => 'datetime',
    ];

    /**
     * Record one per-record sync outcome (shown on the Sync History page).
     * Never throws: history is best-effort and must not break a sync run.
     *
     * @param  'erply_pull'|'shopify_push'  $direction
     * @param  'success'|'failed'|'pending'|'skipped'  $status
     */
    public static function record(
        string $direction,
        string $entityType,
        string|int|null $entityId,
        string $status,
        ?string $error = null,
        ?array $request = null,
        ?array $response = null,
        int $retryCount = 0,
    ): void {
        try {
            static::create([
                'direction' => $direction,
                'entity_type' => $entityType,
                'erply_entity_id' => $entityId === null ? null : (string) $entityId,
                'status' => $status,
                'error_message' => $error === null ? null : mb_substr($error, 0, 2000),
                'request_data' => $request,
                'response_data' => $response,
                'retry_count' => $retryCount,
                'synced_at' => now(),
            ]);
            \App\Support\Realtime::sync($entityType);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
