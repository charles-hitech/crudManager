<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Settings\Models\AppSetting;
use Tests\TestCase;

class InspectGuardTest extends TestCase
{
    use DatabaseTransactions;

    public function test_inspect_is_allowed_unless_switched_off(): void
    {
        AppSetting::setMany(['allow_inspect' => '']);
        $this->assertTrue(AppSetting::inspectAllowed());
        AppSetting::setMany(['allow_inspect' => '1']);
        $this->assertTrue(AppSetting::inspectAllowed());
        AppSetting::setMany(['allow_inspect' => '0']);
        $this->assertFalse(AppSetting::inspectAllowed());
    }

    public function test_login_page_loads_the_guard_only_when_inspect_is_off(): void
    {
        AppSetting::setMany(['allow_inspect' => '1']);
        $this->get('/login')->assertOk()->assertDontSee('assets/js/guard.js', false);

        AppSetting::setMany(['allow_inspect' => '0']);
        $this->get('/login')->assertOk()->assertSee('assets/js/guard.js', false);
    }
}
