<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\MenuManagement\Database\Seeders\MenuManagementDatabaseSeeder;
use Modules\UserManagement\Database\Seeders\UserManagementDatabaseSeeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database with the same baseline reference
     * data the legacy migrations shipped (modes, menu/permissions,
     * default superadmin).
     */
    public function run(): void
    {
        $this->call([
            CoreDatabaseSeeder::class,
            MenuManagementDatabaseSeeder::class,
            UserManagementDatabaseSeeder::class,
        ]);
    }
}
