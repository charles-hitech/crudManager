<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every company gets its own Admin and User roles (copies of the global templates), and existing
 * users on the global admin/user roles move to the copy of the company they belong to.
 * A user in several companies is moved using their first company.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Company and Role use SoftDeletes, so their queries need deleted_at. On a fresh database the
        // soft-deletes migration (2026_11_19_500000) has not run yet, so add the column here first.
        // It is skipped there if the column already exists; same index name, so nothing is duplicated.
        foreach (['companies', 'roles'] as $name) {
            if (Schema::hasTable($name) && ! Schema::hasColumn($name, 'deleted_at')) {
                Schema::table($name, function (Blueprint $table) use ($name) {
                    $table->softDeletes();
                    $table->index('deleted_at', "idx_{$name}_deleted_at");
                });
            }
        }

        $maps = [];
        foreach (DB::table('companies')->orderBy('id')->pluck('id') as $companyId) {
            $maps[$companyId] = Role::provisionForCompany((int) $companyId);
        }

        foreach (DB::table('users')->whereIn('role', array_keys(Role::TEMPLATES))->get(['id', 'role']) as $u) {
            $companyId = DB::table('company_user')->where('user_id', $u->id)->orderBy('company_id')->value('company_id');
            $slug = $maps[$companyId][$u->role] ?? null;
            if ($slug) {
                DB::table('users')->where('id', $u->id)->update(['role' => $slug]);
            }
        }
    }

    public function down(): void
    {
        // Not reversible: company roles and user assignments are kept.
    }
};
