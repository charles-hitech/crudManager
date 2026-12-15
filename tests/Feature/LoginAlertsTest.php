<?php

namespace Tests\Feature;

use App\Support\LoginAlerts;
use Tests\TestCase;

class LoginAlertsTest extends TestCase
{
    public function test_typed_name_is_masked_and_password_like_text_is_dropped(): void
    {
        $this->assertSame('ad***', LoginAlerts::maskTyped('admin'));
        $this->assertSame('jo***@example.com', LoginAlerts::maskTyped('john@example.com'));
        $this->assertNull(LoginAlerts::maskTyped('Pa55w0rd!xyz'));
        $this->assertNull(LoginAlerts::maskTyped('two words'));
        $this->assertNull(LoginAlerts::maskTyped(str_repeat('a', 60)));
        $this->assertNull(LoginAlerts::maskTyped(''));
    }
}
