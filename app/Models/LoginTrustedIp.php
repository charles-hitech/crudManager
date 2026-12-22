<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\UsesCentralConnection;

class LoginTrustedIp extends Model
{
    use UsesCentralConnection;

    protected $table = 'login_trusted_ips';

    protected $guarded = [];
}
