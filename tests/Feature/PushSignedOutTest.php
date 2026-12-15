<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PushNotifier;
use Illuminate\Support\Facades\Schema;
use Modules\Settings\Models\PushDevice;
use Tests\TestCase;

/** "Keep alerts on this device after sign out": the flag, who may set it, and the 30 day limit. Removes its own rows. */
class PushSignedOutTest extends TestCase
{
    private const HASHES = ['t-signed-out-a', 't-signed-out-b', 't-signed-out-old'];

    private ?User $user = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('push_devices') || ! Schema::hasColumn('push_devices', 'signed_out_at')) {
            $this->markTestSkipped('Run the migrations first.');
        }
        $this->user = User::query()->where('is_active', true)->first();
        if (! $this->user) {
            $this->markTestSkipped('Needs one active user.');
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        PushDevice::query()->whereIn('endpoint_hash', array_map(fn ($h) => hash('sha256', $h), self::HASHES))->delete();
    }

    private function device(string $endpoint, array $extra = []): PushDevice
    {
        return PushDevice::create(array_merge([
            'user_id' => $this->user->id, 'provider' => 'webpush', 'endpoint' => $endpoint, 'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => 'x', 'auth' => 'y', 'label' => 'Test',
        ], $extra));
    }

    public function test_signed_out_endpoint_marks_only_the_callers_device(): void
    {
        $mine = $this->device('t-signed-out-a');
        $other = $this->device('t-signed-out-b', ['user_id' => $this->user->id + 100000]);

        $this->actingAs($this->user)->postJson('/push/signed-out', ['endpoint' => 't-signed-out-a'])->assertOk()->assertJson(['marked' => 1]);
        $this->actingAs($this->user)->postJson('/push/signed-out', ['endpoint' => 't-signed-out-b'])->assertOk()->assertJson(['marked' => 0]);

        $this->assertNotNull($mine->fresh()->signed_out_at);
        $this->assertNull($other->fresh()->signed_out_at);
    }

    public function test_a_device_signed_out_for_over_30_days_stops_getting_alerts(): void
    {
        $fresh = $this->device('t-signed-out-a', ['signed_out_at' => now()->subDays(2)]);
        $old = $this->device('t-signed-out-old', ['signed_out_at' => now()->subDays(PushDevice::SIGNED_OUT_DAYS + 1)]);

        $ids = collect(PushNotifier::devices('webpush', null))->pluck('id');

        $this->assertTrue($ids->contains($fresh->id));
        $this->assertFalse($ids->contains($old->id));
    }
}
