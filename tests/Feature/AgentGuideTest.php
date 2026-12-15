<?php

namespace Tests\Feature;

use Modules\Dashboard\Support\AgentGuide;
use Tests\TestCase;

/** The agent's "how does it work" answers: topic matching, complete content and no secrets. */
class AgentGuideTest extends TestCase
{
    public function test_phrases_map_to_the_right_topic(): void
    {
        $this->assertSame('two_factor', AgentGuide::topicFor('how does two factor work'));
        $this->assertSame('master_pin', AgentGuide::topicFor('explain the master pin'));
        $this->assertSame('data_protection', AgentGuide::topicFor('how does data protection work?'));
        $this->assertSame('security_scan', AgentGuide::topicFor('how does the security scan work'));
        $this->assertSame('features', AgentGuide::topicFor('how do feature settings work'));
        $this->assertSame('cron', AgentGuide::topicFor('how do cron jobs work'));
        $this->assertNull(AgentGuide::topicFor('what is the weather'));
        $this->assertSame('security', AgentGuide::resolve('nonsense'));
    }

    public function test_every_topic_has_steps_and_an_open_link(): void
    {
        foreach (AgentGuide::topics() as $slug => $t) {
            $this->assertNotEmpty($t['title'], $slug);
            $this->assertNotEmpty($t['summary'], $slug);
            $this->assertGreaterThanOrEqual(3, count($t['steps']), $slug);
            $this->assertStringStartsWith('/', $t['menu'][2], $slug);
        }
    }

    public function test_guide_never_reads_secret_settings(): void
    {
        $source = file_get_contents((new \ReflectionClass(AgentGuide::class))->getFileName());
        foreach (['cron_access_key', 'mail_password', 'mail_username', 'mail_host', 'backup_remote_password', 'backup_remote_key', 'backup_remote_host', 'backup_remote_username', 'developer_email'] as $secret) {
            $this->assertStringNotContainsString("'".$secret."'", $source, $secret);
        }
    }
}
