<?php

namespace Tests\Feature;

use App\Events\NotificationAdded;
use App\Models\Role;
use App\Models\User;
use App\Support\Realtime;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Modules\MenuManagement\Services\MenuAccessService;
use Tests\TestCase;

/** The Security menu is for super admins only; the bell is refreshed over the socket. No database rows are written. */
class SecurityMenuAndBellTest extends TestCase
{
    private function user(bool $super): User
    {
        $user = new User;
        $user->forceFill(['id' => 777, 'username' => 'u', 'role' => $super ? 'superadmin' : 'user', 'is_active' => true]);
        $role = new Role;
        $role->forceFill(['slug' => $user->role, 'is_super' => $super]);
        $user->setRelation('roleModel', $role);

        return $user;
    }

    public function test_security_menu_is_super_admin_only(): void
    {
        $this->assertTrue(MenuAccessService::isSuperOnly('security'));
        $svc = app(MenuAccessService::class);

        $this->assertTrue($svc->canRead($this->user(true), 'security'));
        $this->assertTrue($svc->canWrite($this->user(true), 'security'));
        $this->assertFalse($svc->canRead($this->user(false), 'security'));
        $this->assertFalse($svc->canWrite($this->user(false), 'security'));
    }

    public function test_the_security_page_refuses_guests(): void
    {
        $this->get('/settings/security')->assertRedirect('/login');
    }

    public function test_notification_event_goes_to_each_users_private_channel(): void
    {
        $e = new NotificationAdded([3, 9]);

        $this->assertSame('NotificationAdded', $e->broadcastAs());
        $this->assertSame([], $e->broadcastWith()); // a signal only, no text
        $names = array_map(fn (PrivateChannel $c) => $c->name, $e->broadcastOn());
        $this->assertSame(['private-App.Models.User.3', 'private-App.Models.User.9'], $names);
    }

    public function test_realtime_notification_fires_once_for_all_users_when_the_socket_is_available(): void
    {
        Cache::flush();
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k']);
        Event::fake([NotificationAdded::class]);

        Realtime::notification([5, 5, 6]);

        Event::assertDispatchedTimes(NotificationAdded::class, 1);
        Event::assertDispatched(NotificationAdded::class, fn ($e) => $e->userIds === [5, 6]);
    }

    public function test_realtime_notification_does_nothing_without_reverb_or_users(): void
    {
        Cache::flush();
        Event::fake([NotificationAdded::class]);

        config(['broadcasting.default' => 'null']);
        Realtime::notification([5]);

        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k']);
        Realtime::notification([]);

        Event::assertNotDispatched(NotificationAdded::class);
    }
}
