<?php

namespace Modules\Core\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Models\Mode;

class ModeSeeder extends Seeder
{
    public function run(): void
    {
        Mode::query()->firstOrCreate(
            ['name' => 'demo'],
            ['label' => 'Demo (Test)', 'is_active' => true, 'cron_enabled' => false]
        );

        Mode::query()->firstOrCreate(
            ['name' => 'live'],
            ['label' => 'Live (Production)', 'is_active' => false, 'cron_enabled' => false]
        );
    }
}
