<?php

namespace Modules\SyncCore\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\BelongsToCompany;
use Modules\Core\Traits\BelongsToMode;
use Modules\Core\Traits\HasUserstamps;

class ApiPayload extends Model
{
    use BelongsToCompany;
    use BelongsToMode;
    use HasUserstamps;
    use SoftDeletes;

    const UPDATED_AT = null;

    protected $fillable = [
        'mode',
        'entity_type',
        'entity_id',
        'erply_id',
        'direction',
        'api_endpoint',
        'http_method',
        'payload',
        'http_status',
        'error_message',
    ];

    protected $casts = [
        'payload' => 'array',
    ];
}
