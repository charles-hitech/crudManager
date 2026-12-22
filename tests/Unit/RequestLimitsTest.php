<?php

namespace Tests\Unit;

use App\Support\RequestLimits;
use Modules\Settings\Models\AppSetting;
use PHPUnit\Framework\TestCase;

class RequestLimitsTest extends TestCase
{
    public function test_blank_invalid_and_null_use_the_default(): void
    {
        $this->assertSame(10, RequestLimits::clamp(null, 10));
        $this->assertSame(10, RequestLimits::clamp('', 10));
        $this->assertSame(10, RequestLimits::clamp('abc', 10));
    }

    public function test_values_are_clamped_to_range(): void
    {
        $this->assertSame(1, RequestLimits::clamp('0', 10));
        $this->assertSame(1, RequestLimits::clamp('-5', 10));
        $this->assertSame(1000, RequestLimits::clamp('99999', 10));
        $this->assertSame(42, RequestLimits::clamp('42', 10));
    }

    public function test_every_group_has_a_setting_key_and_default(): void
    {
        $this->assertSame(['rl_login', 'rl_sensitive', 'rl_monitor', 'rl_general'], RequestLimits::keys());
        foreach (RequestLimits::GROUPS as [$key, $default]) {
            $this->assertGreaterThanOrEqual(RequestLimits::MIN, $default);
            $this->assertContains($key, AppSetting::GLOBAL_KEYS);
        }
    }
}
