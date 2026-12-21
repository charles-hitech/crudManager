<?php

namespace Modules\Company\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Modules\Core\Tenancy\TenantManager;
use Modules\Core\Traits\HasUserstamps;
use Modules\Core\Traits\UsesCentralConnection;

class Company extends Model
{
    use HasUserstamps;
    use SoftDeletes;
    use UsesCentralConnection;

    protected $fillable = ['name', 'slug', 'accent', 'is_active', 'is_down', 'down_at', 'down_until', 'down_message', 'db_name', 'db_host', 'db_username', 'db_password', 'db_ready', 'tenancy_enabled', 'db_created_at', 'db_data_moved_at'];

    protected $hidden = ['db_password'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean', 'is_down' => 'boolean', 'down_at' => 'datetime', 'down_until' => 'datetime',
            'db_ready' => 'boolean', 'tenancy_enabled' => 'boolean', 'db_password' => 'encrypted', 'db_created_at' => 'datetime', 'db_data_moved_at' => 'datetime',
        ];
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'company_user');
    }

    /** Tables whose live rows block deleting a company (company_id based). Add company-scoped data tables here. */
    private const DATA_TABLES = [
    ];

    /** What still depends on this company (users and any DATA_TABLES rows), or null when nothing does. */
    public function activeChildren(): ?string
    {
        $found = [];
        if (DB::table('company_user')->where('company_id', $this->id)->exists()) {
            $found[] = 'users';
        }
        // Look in the company's own database when it is in use, else in the shared one.
        TenantManager::run($this, function () use (&$found) {
            foreach (self::DATA_TABLES as $t) {
                if (TenantManager::connection()->table($t)->where('company_id', $this->id)->whereNull('deleted_at')->exists()) {
                    $found[] = str_replace('_', ' ', $t);
                }
            }
        });

        return $found ? implode(', ', $found) : null;
    }

    /** menu_keys assigned to this company. */
    public function menuKeys(): array
    {
        return DB::table('company_menus')->where('company_id', $this->id)->pluck('menu_key')->all();
    }
}
