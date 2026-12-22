<?php

namespace Tests\Feature;

use App\Support\Llm\LlmChain;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Http\Controllers\AiAdminController;
use Tests\TestCase;

/** Priority order, automatic switch on a free-limit error, rest period and recovery. */
class LlmChainTest extends TestCase
{
    private const CID = 991;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instance(ActivityLogger::class, \Mockery::mock(ActivityLogger::class)->shouldIgnoreMissing()); // never write to the real activity log
        foreach (['gemini', 'groq', 'openai'] as $p) {
            LlmChain::clear(self::CID, $p);
        }
    }

    protected function tearDown(): void
    {
        foreach (['gemini', 'groq', 'openai'] as $p) {
            LlmChain::clear(self::CID, $p);
        }
        $this->travelBack();
        parent::tearDown();
    }

    private function chain(): array
    {
        return [
            ['provider' => 'gemini', 'model' => '', 'key' => 'GEM-KEY', 'enabled' => true],
            ['provider' => 'groq', 'model' => 'g-model', 'key' => 'GROQ-KEY', 'enabled' => true],
        ];
    }

    private function ok(string $text): PromiseInterface
    {
        return Http::response(['choices' => [['message' => ['content' => $text]]]]);
    }

    public function test_the_first_service_answers_when_it_works(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => $this->ok('from gemini'), 'api.groq.com/*' => $this->ok('from groq')]);

        $r = LlmChain::run($this->chain(), self::CID, 's', [['role' => 'user', 'content' => 'q']]);

        $this->assertSame(['gemini', false, 'from gemini'], [$r['provider'], $r['fell_back'], $r['text']]);
        Http::assertSentCount(1);
    }

    public function test_a_free_limit_switches_to_the_next_service_and_the_first_rests(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 429), 'api.groq.com/*' => Http::sequence()->push(['choices' => [['message' => ['content' => 'from groq']]]])->push(['choices' => [['message' => ['content' => 'groq again']]]])]);

        $r = LlmChain::run($this->chain(), self::CID, 's', [['role' => 'user', 'content' => 'q']]);
        $this->assertSame(['groq', true], [$r['provider'], $r['fell_back']]);
        $this->assertSame('resting', LlmChain::status(self::CID, 'gemini')['state']);
        $this->assertSame('quota', LlmChain::status(self::CID, 'gemini')['code']);

        // The next question does not call Gemini at all: 1 Gemini call (the 429) + 2 Groq calls in total.
        $r2 = LlmChain::run($this->chain(), self::CID, 's', [['role' => 'user', 'content' => 'q2']]);
        $this->assertSame('groq again', $r2['text']);
        Http::assertSentCount(3);
    }

    public function test_the_first_service_is_tried_again_once_its_rest_is_over(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()->push([], 429)->push(['choices' => [['message' => ['content' => 'gemini is back']]]]), 'api.groq.com/*' => $this->ok('from groq')]);

        LlmChain::run($this->chain(), self::CID, 's', [['role' => 'user', 'content' => 'q']]);
        $this->travel(31)->minutes();
        $r = LlmChain::run($this->chain(), self::CID, 's', [['role' => 'user', 'content' => 'q']]);

        $this->assertSame('gemini', $r['provider'], 'priority order is restored');
        $this->assertSame('ready', LlmChain::status(self::CID, 'gemini')['state']);
    }

    public function test_retry_after_sets_the_rest_and_a_refused_key_is_skipped(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 429, ['Retry-After' => '3600']), 'api.groq.com/*' => Http::response([], 401), 'api.openai.com/*' => $this->ok('from openai')]);
        $chain = array_merge($this->chain(), [['provider' => 'openai', 'model' => '', 'key' => 'OAI', 'enabled' => true]]);

        $r = LlmChain::run($chain, self::CID, 's', [['role' => 'user', 'content' => 'q']]);

        $this->assertSame('openai', $r['provider']);
        $this->assertGreaterThan(time() + 3000, LlmChain::status(self::CID, 'gemini')['until'], 'Retry-After wins over the default');
        $this->assertSame('auth', LlmChain::status(self::CID, 'groq')['code']);
    }

    public function test_everything_failing_gives_one_safe_message(): void
    {
        Http::fake(['*' => Http::response(['error' => 'GEM-KEY leaked'], 429)]);

        $r = LlmChain::run($this->chain(), self::CID, 's', [['role' => 'user', 'content' => 'q']]);

        $this->assertFalse($r['ok']);
        $this->assertSame(LlmChain::ALL_FAILED, $r['error']);
        $this->assertStringNotContainsString('KEY', $r['error']);
    }

    public function test_disabled_or_keyless_services_are_never_called(): void
    {
        Http::fake(['*' => $this->ok('x')]);
        $chain = [
            ['provider' => 'gemini', 'model' => '', 'key' => 'K', 'enabled' => false],
            ['provider' => 'groq', 'model' => '', 'key' => '', 'enabled' => true],
        ];

        $r = LlmChain::run($chain, self::CID, 's', [['role' => 'user', 'content' => 'q']]);

        $this->assertFalse($r['ok']);
        Http::assertNothingSent();
    }

    public function test_only_delete_key_removal_and_switching_need_the_master_password(): void
    {
        $e = fn (string $p, string $key = 'enc', bool $on = true) => ['provider' => $p, 'model' => '', 'key_enc' => $key, 'enabled' => $on];
        $stored = [$e('gemini'), $e('groq')];
        $f = fn (array $new, bool $was = true, bool $now = true) => AiAdminController::sensitiveChanges($stored, $new, $was, $now);

        $this->assertSame([], $f([$e('groq'), $e('gemini')]), 'reordering is free');
        $this->assertSame([], $f([$e('gemini', 'new-enc'), $e('groq'), $e('openai', 'k')]), 'a new key and adding a service are free');
        $this->assertSame(['deleted groq'], $f([$e('gemini')]));
        $this->assertSame(['key removed from gemini'], $f([$e('gemini', ''), $e('groq')]));
        $this->assertSame(['groq switched off'], $f([$e('gemini'), $e('groq', 'enc', false)]));
        $this->assertSame(['assistant switched off'], $f([$e('gemini'), $e('groq')], true, false));
        $this->assertCount(2, $f([$e('gemini')], false, true), 'delete + master switch');
    }

    public function test_clear_gives_a_service_a_fresh_chance(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 429), 'api.groq.com/*' => $this->ok('g')]);
        LlmChain::run($this->chain(), self::CID, 's', [['role' => 'user', 'content' => 'q']]);
        $this->assertSame('resting', LlmChain::status(self::CID, 'gemini')['state']);

        LlmChain::clear(self::CID, 'gemini');
        $this->assertSame('ready', LlmChain::status(self::CID, 'gemini')['state']);
    }
}
