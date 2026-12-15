<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 50)->unique();
            $table->string('description', 255)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_super')->default(false)->comment('bypasses every permission check');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('roles')->insert([
            ['name' => 'Super Admin', 'slug' => 'superadmin', 'description' => 'Full access to everything', 'is_system' => true, 'is_super' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Admin', 'slug' => 'admin', 'description' => 'Administrative access', 'is_system' => true, 'is_super' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'User', 'slug' => 'user', 'description' => 'Standard access', 'is_system' => true, 'is_super' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Role ENUM -> free-form slug so roles can be created dynamically.
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 50)->default('user')->change();
            $table->string('username', 50)->nullable()->unique('uq_username')->after('name');
        });

        $taken = [];
        foreach (DB::table('users')->orderBy('id')->get(['id', 'email']) as $u) {
            $base = Str::slug(Str::before($u->email, '@'), '.') ?: 'user';
            $name = $base;
            $i = 1;
            while (isset($taken[$name])) {
                $name = $base.(++$i);
            }
            $taken[$name] = true;
            DB::table('users')->where('id', $u->id)->update(['username' => $name]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('uq_username');
            $table->dropColumn('username');
        });
        Schema::dropIfExists('roles');
    }
};
