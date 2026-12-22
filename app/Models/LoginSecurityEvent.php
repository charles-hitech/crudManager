<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\UsesCentralConnection;

class LoginSecurityEvent extends Model
{
    use UsesCentralConnection;

    public const UPDATED_AT = null;

    protected $table = 'login_security_events';

    protected $guarded = [];

    protected $casts = ['created_at' => 'datetime'];
}
