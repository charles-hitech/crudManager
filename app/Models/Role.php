<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Company\Models\Company;
use Modules\Core\Traits\HasUserstamps;
use Modules\Core\Traits\UsesCentralConnection;

class Role extends Model
{
    use HasUserstamps;
    use SoftDeletes;
    use UsesCentralConnection;

    protected $fillable = ['company_id', 'name', 'slug', 'description', 'is_system', 'is_super', 'is_system_user', 'is_active'];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_super' => 'boolean',
            'is_system_user' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function users()
    {
        return $this->hasMany(User::class, 'role', 'slug');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /** Global system roles every company sees. The global admin/user are only templates for each company's own copy. */
    public const SHARED_SLUGS = ['superadmin', 'developer']; // seeded as is_system_user = true

    /** Template roles copied into every company (global slug => name). */
    public const TEMPLATES = ['admin' => 'Admin', 'user' => 'User'];

    /** The company's own roles plus the shared system roles (Super Admin, Developer). */
    public function scopeVisibleToCompany(Builder $q, int $companyId, ?bool $seeSystem = null): Builder
    {
        // System-user roles (Super Admin, Developer) are only visible to users who are system users themselves.
        $seeSystem ??= (bool) auth()->user()?->isSystemUser();

        return $q->where(fn ($w) => $w->where('roles.company_id', $companyId)
            ->when($seeSystem, fn ($x) => $x->orWhere(fn ($g) => $g->whereNull('roles.company_id')->where('roles.is_system_user', true))));
    }

    /**
     * Give a company its own Admin and User roles (copies of the global templates, with the template's
     * menu access limited to what the company has). Safe to run again: existing copies are kept.
     * Returns [templateSlug => companySlug].
     */
    public static function provisionForCompany(int $companyId): array
    {
        $company = Company::find($companyId);
        if (! $company) {
            return [];
        }
        $menuKeys = DB::table('company_menus')->where('company_id', $companyId)->pluck('menu_key')->all();
        $map = [];

        foreach (self::TEMPLATES as $tplSlug => $name) {
            $tpl = static::whereNull('company_id')->where('slug', $tplSlug)->first();
            if (! $tpl) {
                continue;
            }
            $existing = static::where('company_id', $companyId)->where('name', $name)->first();
            if ($existing) {
                $map[$tplSlug] = $existing->slug;

                continue;
            }

            $base = Str::slug($company->slug.' '.$name, '_');
            $slug = $base;
            for ($i = 2; static::where('slug', $slug)->exists(); $i++) {
                $slug = $base.'_'.$i;
            }

            static::create([
                'company_id' => $companyId, 'name' => $name, 'slug' => $slug, 'description' => $tpl->description,
                'is_active' => true, 'is_system' => false, 'is_super' => false,
            ]);

            $rows = DB::table('menu_role_permissions')->where('role', $tplSlug)
                ->whereIn('menu_key', $menuKeys)->get()
                ->map(fn ($p) => ['menu_key' => $p->menu_key, 'role' => $slug, 'access_level' => $p->access_level])->all();
            if ($rows) {
                DB::table('menu_role_permissions')->insert($rows);
            }
            $map[$tplSlug] = $slug;
        }

        return $map;
    }

    public function isGlobal(): bool
    {
        return $this->company_id === null;
    }
}
