<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasUserstamps;
use Modules\Core\Traits\UsesCentralConnection;

class Mode extends Model
{
    use HasUserstamps;
    use SoftDeletes;
    use UsesCentralConnection;

    protected $fillable = [
        'name',
        'label',
        'is_active',
        'cron_enabled',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'cron_enabled' => 'boolean',
    ];
}
