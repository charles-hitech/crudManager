<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\BelongsToCompany;
use Modules\Core\Traits\HasUserstamps;

class ActivityLog extends Model
{
    use BelongsToCompany;
    use HasUserstamps;
    use SoftDeletes;

    protected $table = 'activity_log';

    const UPDATED_AT = null;

    protected $fillable = [
        'level',
        'category',
        'message',
        'context',
        'user_id',
        'ip_address',
    ];

    protected $casts = [
        'context' => 'array',
        'created_at' => 'datetime',
    ];
}
