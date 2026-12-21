<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CronKeyMasterPinTest extends TestCase
{
    public function test_saving_the_cron_access_key_needs_the_master_password(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->first(
            fn ($r) => $r->uri() === 'settings/cron/key' && in_array('POST', $r->methods(), true)
        );

        $this->assertNotNull($route, 'cron key route exists');
        $this->assertContains('master.pin', $route->gatherMiddleware());
    }
}
