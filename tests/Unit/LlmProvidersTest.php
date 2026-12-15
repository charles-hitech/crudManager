<?php

namespace Tests\Unit;

use App\Support\Llm\LlmProviders;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LlmProvidersTest extends TestCase
{
    public function test_registry_lists_free_and_paid_providers(): void
    {
        $this->assertTrue(LlmProviders::all()['gemini']['free']);
        $this->assertTrue(LlmProviders::all()['groq']['free']);
        $this->assertFalse(LlmProviders::all()['claude']['free']);
        $this->assertNull(LlmProviders::get('nope'));
    }

    public function test_every_service_has_a_key_guide(): void
    {
        foreach (LlmProviders::all() as $key => $p) {
            $this->assertStringStartsWith('https://', $p['key_url'], $key);
            $this->assertNotEmpty($p['steps'], $key);
            $this->assertNotSame('', $p['prefix'], $key);
            $this->assertNotSame('', $p['limits'], $key);
        }
    }

    public function test_openai_compatible_answer_and_auth_header(): void
    {
        Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => ' Hello ']]]])]);
        $r = LlmProviders::get('groq')->chat('KEY', 'm', 'sys', [['role' => 'user', 'content' => 'hi']]);

        $this->assertTrue($r['ok']);
        $this->assertSame('Hello', $r['text']);
        Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer KEY') && $req['messages'][0]['role'] === 'system' && $req['model'] === 'm');
    }

    public function test_claude_uses_the_messages_api(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Hi there']]])]);
        $r = LlmProviders::get('claude')->chat('KEY', 'm', 'sys', [['role' => 'user', 'content' => 'hi']]);

        $this->assertSame('Hi there', $r['text']);
        Http::assertSent(fn ($req) => $req->hasHeader('x-api-key', 'KEY') && $req['system'] === 'sys');
    }

    public function test_errors_are_generic_and_never_echo_the_provider_body_or_key(): void
    {
        Http::fake(['api.groq.com/*' => Http::sequence()->push(['error' => ['message' => 'bad key SECRET-KEY']], 401)->push([], 429)]);
        $r = LlmProviders::get('groq')->chat('SECRET-KEY', 'm', 's', [['role' => 'user', 'content' => 'x']]);

        $this->assertFalse($r['ok']);
        $this->assertStringNotContainsString('SECRET-KEY', (string) $r['error']);
        $this->assertStringContainsString('key was refused', $r['error']);
        $busy = LlmProviders::get('groq')->chat('k', 'm', 's', []);
        $this->assertStringContainsString('busy', $busy['error']);
        $this->assertSame('quota', $busy['code']);
        $this->assertSame('auth', $r['code']);
    }

    public function test_models_lists_only_chat_models_and_strips_the_google_prefix(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['data' => [['id' => 'models/gemini-2.5-flash'], ['id' => 'models/text-embedding-004'], ['id' => 'models/gemini-2.5-pro'], ['id' => 'models/imagen-3.0']]]),
            'api.anthropic.com/*' => Http::response(['data' => [['id' => 'claude-haiku-5-5']]]),
        ]);

        $g = LlmProviders::get('gemini')->models('KEY');
        $this->assertSame(['gemini-2.5-flash', 'gemini-2.5-pro'], $g['models']);
        Http::assertSent(fn ($req) => $req->method() === 'GET' && str_ends_with($req->url(), '/v1beta/openai/models') && $req->hasHeader('Authorization', 'Bearer KEY'));
        $this->assertSame(['claude-haiku-5-5'], LlmProviders::get('claude')->models('K')['models']);
    }

    public function test_a_model_not_found_error_carries_a_cleaned_detail_for_the_admin(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([['error' => ['message' => "models/x is not found for API version v1beta.\nKEY-123 AAAAAAAAAABBBBBBBBBBCCCCCCCCCCDDDD"]]], 404)]);
        $r = LlmProviders::get('gemini')->chat('KEY-123', 'x', 's', [['role' => 'user', 'content' => 'q']]);

        $this->assertSame('model', $r['code']);
        $this->assertStringContainsString('is not found for API version v1beta', $r['detail']);
        $this->assertStringNotContainsString('KEY-123', $r['detail']);
        $this->assertStringNotContainsString('AAAAAAAAAA', $r['detail']);
        $this->assertStringNotContainsString('KEY-123', $r['error'], 'the user-facing error never has it');
    }

    public function test_models_failure_is_generic(): void
    {
        Http::fake(['api.groq.com/*' => Http::response(['error' => 'SECRET'], 401)]);
        $r = LlmProviders::get('groq')->models('SECRET');

        $this->assertFalse($r['ok']);
        $this->assertStringNotContainsString('SECRET', (string) $r['error']);
    }

    public function test_retry_after_is_passed_on_for_a_quota_error(): void
    {
        Http::fake(['api.groq.com/*' => Http::response([], 429, ['Retry-After' => '120'])]);
        $r = LlmProviders::get('groq')->chat('k', 'm', 's', []);

        $this->assertSame(['quota', 120], [$r['code'], $r['retry_after']]);
    }
}
