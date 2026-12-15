<?php

namespace Modules\MenuManagement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasUserstamps;
use Modules\Core\Traits\UsesCentralConnection;

class MenuRolePermission extends Model
{
    use HasUserstamps;
    use SoftDeletes;
    use UsesCentralConnection;

    public $timestamps = false;

    protected $fillable = [
        'menu_key',
        'role',
        'access_level',
    ];

    public function menuItem()
    {
        return $this->belongsTo(MenuItem::class, 'menu_key', 'menu_key');
    }
}
