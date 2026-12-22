<?php

namespace Tests\Unit;

use App\Models\User;
use App\View\Composers\SidebarComposer;
use Modules\Company\Http\Controllers\CompanyController;
use Modules\MenuManagement\Services\MenuAccessService;
use Tests\TestCase;

/** The Login Security menu (IPs, usernames, browsers, block / unblock) is for super admins only, whatever the role permissions say. */
class LoginSecurityAccessTest extends TestCase
{
    private function user(bool $super, string $role = 'admin'): User
    {
        $u = new User(['role' => $role]);
        $u->setRelation('roleModel', (object) ['is_super' => $super, 'is_active' => true, 'name' => $role]);

        return $u;
    }

    public function test_menu_is_listed_as_super_only_everywhere(): void
    {
        $this->assertTrue(MenuAccessService::isSuperOnly('login-security'));

        $company = (new \ReflectionClass(CompanyController::class))->getReflectionConstant('SUPER_ONLY')->getValue();
        $this->assertContains('login-security', $company, 'a company can never be given this menu');

        $sidebar = (new \ReflectionClass(SidebarComposer::class))->getReflectionConstant('ALWAYS_FOR_SUPER')->getValue();
        $this->assertContains('login-security', $sidebar);
    }

    public function test_only_a_super_admin_can_read_or_write_it(): void
    {
        $svc = new MenuAccessService;
        foreach (['admin', 'user', 'developer'] as $role) {
            $u = $this->user(false, $role);
            $this->assertFalse($svc->canRead($u, 'login-security'), "{$role} must not read it");
            $this->assertFalse($svc->canWrite($u, 'login-security'), "{$role} must not write it");
        }
        $super = $this->user(true, 'superadmin');
        $this->assertTrue($svc->canRead($super, 'login-security'));
        $this->assertTrue($svc->canWrite($super, 'login-security'));
    }
}
