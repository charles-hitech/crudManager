<?php

namespace Modules\Settings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\BelongsToCompany;
use Modules\Core\Traits\BelongsToMode;
use Modules\Core\Traits\HasUserstamps;

class Setting extends Model
{
    use BelongsToCompany;
    use BelongsToMode;
    use HasUserstamps;
    use SoftDeletes;

    protected $fillable = [
        'mode',
        'setting_key',
        'setting_value',
    ];
}
