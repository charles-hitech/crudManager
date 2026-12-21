<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\UsesCentralConnection;

class LoginIpStrike extends Model
{
    use UsesCentralConnection;

    protected $table = 'login_ip_strikes';

    protected $guarded = [];

    protected $casts = ['last_failed_at' => 'datetime', 'blocked_at' => 'datetime'];
}
