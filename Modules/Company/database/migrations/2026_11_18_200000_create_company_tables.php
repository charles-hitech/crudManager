<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name', 150)->unique();
            $t->string('slug', 160)->unique();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('company_menus', function (Blueprint $t) {
            $t->unsignedBigInteger('company_id');
            $t->string('menu_key', 60);
            $t->primary(['company_id', 'menu_key']);
            $t->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $t->foreign('menu_key')->references('menu_key')->on('menu_items')->cascadeOnDelete()->cascadeOnUpdate();
        });

        Schema::create('company_user', function (Blueprint $t) {
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->primary(['company_id', 'user_id']);
            $t->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        // Companies page first so the Default company gets it too is NOT wanted: it is super-admin only.
        DB::table('menu_items')->insertOrIgnore([
            'menu_key' => 'companies', 'label' => 'Companies', 'description' => 'Create companies and assign menus and users',
            'icon' => 'buildings', 'route' => '/companies', 'section' => 'Administration', 'sort_order' => 160,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Default company keeps today's behaviour: all existing menus and users belong to it.
        $companyId = DB::table('companies')->insertGetId(['name' => 'Default Company', 'slug' => 'default', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('menu_items')->where('menu_key', '!=', 'companies')->pluck('menu_key')
            ->each(fn ($k) => DB::table('company_menus')->insert(['company_id' => $companyId, 'menu_key' => $k]));
        DB::table('users')->pluck('id')->each(fn ($id) => DB::table('company_user')->insert(['company_id' => $companyId, 'user_id' => $id]));

        // Developer role: same menu permissions as admin; reaches companies via company_user.
        if (! DB::table('roles')->where('slug', 'developer')->exists()) {
            DB::table('roles')->insert([
                'name' => 'Developer', 'slug' => 'developer', 'description' => 'Can switch between assigned companies',
                'is_system' => 1, 'is_super' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (DB::table('menu_role_permissions')->where('role', 'admin')->get() as $p) {
                DB::table('menu_role_permissions')->insert(['menu_key' => $p->menu_key, 'role' => 'developer', 'access_level' => $p->access_level]);
            }
        }
    }

    public function down(): void
    {
        DB::table('menu_role_permissions')->where('role', 'developer')->delete();
        Schema::dropIfExists('company_user');
        Schema::dropIfExists('company_menus');
        Schema::dropIfExists('companies');
        DB::table('menu_items')->where('menu_key', 'companies')->delete();
        DB::table('roles')->where('slug', 'developer')->delete();
    }
};
