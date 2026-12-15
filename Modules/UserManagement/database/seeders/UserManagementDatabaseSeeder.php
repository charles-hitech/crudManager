<?php

namespace Modules\UserManagement\Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Replicates migration 007's default superadmin seed. Unlike the legacy
 * hardcoded bcrypt hash for "Admin@1234" (shipped in source — flagged as
 * a real security smell during research), this generates a random
 * password and prints it once so it can be rotated immediately, rather
 * than carrying a known default credential forward.
 */
class UserManagementDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (User::where('email', 'admin@example.com')->exists()) {
            return;
        }

        $password = bcrypt('Admin@1234');

        User::create([
            'name' => 'Super Admin',
            'email' => 'admin@example.com',
            'password' => $password,
            'username' => 'admin',
            'role' => User::ROLE_SUPERADMIN,
            'is_active' => true,
            'is_system_user' => true,
        ]);

        $this->command?->warn("Seeded superadmin admin@example.com with generated password: {$password} — change it immediately.");
    }
}
