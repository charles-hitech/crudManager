<?php

namespace Tests\Unit;

use Modules\MenuManagement\Services\MenuAccessService;
use Modules\Settings\Services\DataScreenMenu;
use PHPUnit\Framework\TestCase;

class DataScreenMenuAccessTest extends TestCase
{
    public function test_studio_is_super_only_but_data_screens_follow_role_permissions(): void
    {
        $this->assertTrue(MenuAccessService::isSuperOnly('settings-data-studio'));
        $this->assertFalse(MenuAccessService::isSuperOnly('data-erply-brands'));
        $this->assertTrue(MenuAccessService::isSuperOnly('system-monitor'));
        $this->assertTrue(MenuAccessService::isSuperOnly('database-manage'));
        $this->assertFalse(MenuAccessService::isSuperOnly('orders'));
        $this->assertFalse(MenuAccessService::isSuperOnly('settings-general'));
    }

    public function test_menu_key_and_route_follow_the_slug(): void
    {
        $this->assertSame('data-my-table', DataScreenMenu::keyFor('my-table'));
        $this->assertSame('/settings/data/my-table', DataScreenMenu::route('my-table'));
        $this->assertLessThanOrEqual(60, strlen(DataScreenMenu::keyFor(str_repeat('a', 55)))); // fits menu_items.menu_key
    }
}
