<?php

namespace Modules\MenuManagement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasUserstamps;
use Modules\Core\Traits\UsesCentralConnection;

class MenuItem extends Model
{
    use HasUserstamps;
    use SoftDeletes;
    use UsesCentralConnection;

    protected $fillable = [
        'menu_key',
        'label',
        'description',
        'icon',
        'route',
        'section',
        'sort_order',
        'is_active',
        'requires_setting',
        'is_custom',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
        'is_custom' => 'boolean',
    ];

    public function permissions()
    {
        return $this->hasMany(MenuRolePermission::class, 'menu_key', 'menu_key');
    }
}
