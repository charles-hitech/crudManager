<?php

namespace Modules\SyncCore\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\BelongsToCompany;
use Modules\Core\Traits\BelongsToMode;
use Modules\Core\Traits\HasUserstamps;

class SyncState extends Model
{
    use BelongsToCompany;
    use BelongsToMode;
    use HasUserstamps;
    use SoftDeletes;

    protected $table = 'sync_state';

    const CREATED_AT = null;

    protected $fillable = [
        'mode',
        'entity_type',
        'direction',
        'last_sync_at',
        'last_successful_id',
        'records_synced',
    ];

    protected $casts = [
        'last_sync_at' => 'datetime',
        'records_synced' => 'integer',
    ];
}
