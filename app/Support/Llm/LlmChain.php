<?php

namespace App\Support\Llm;

use Illuminate\Support\Facades\Cache;
use Modules\Core\Services\ActivityLogger;

/**
 * Asks the company's AI services in priority order. A service that hit its limit (or refused its key) rests for a while
 * and is skipped without being called; when the rest is over it is tried first again. Never throws, never leaks keys.
 *
 * Entry = ['provider' => 'gemini', 'model' => '', 'key' => 'plain key', 'enabled' => true]
 */
final class LlmChain
{
    /** Minutes a service rests after each kind of failure (a quota Retry-After header wins, capped at 24 h). */
    public const REST = ['quota' => 30, 'auth' => 10, 'model' => 10, 'down' => 2];

    public const ALL_FAILED = 'All the AI services are busy or refused the request. Try again in a few minutes.';

    /**
     * @param  list<array{provider: string, model: string, key: string, enabled: bool}>  $entries
     * @param  list<array{role: string, content: string}>  $messages
     * @return array{ok: bool, text: string, error: ?string, provider: ?string, fell_back: bool, skipped: list<string>}
     */
    public static function run(array $entries, int $companyId, string $system, array $messages, int $maxTokens = 400): array
    {
        $skipped = [];
        $last = null;
        foreach ($entries as $e) {
            $name = (string) ($e['provider'] ?? '');
            $provider = LlmProviders::get($name);
            if (! $provider || empty($e['enabled']) || ($e['key'] ?? '') === '') {
                continue;
            }
            if (self::resting($companyId, $name) !== null) {
                $skipped[] = $name;

                continue;
            }
            $model = trim((string) ($e['model'] ?? '')) ?: LlmProviders::defaultModel($name);
            $r = $provider->chat($e['key'], $model, $system, $messages, $maxTokens);
            if ($r['ok']) {
                return ['ok' => true, 'text' => $r['text'], 'error' => null, 'provider' => $name, 'fell_back' => $skipped !== [] || $last !== null, 'skipped' => $skipped];
            }
            self::rest($companyId, $name, (string) ($r['code'] ?? 'down'), $r['retry_after'] ?? null);
            $skipped[] = $name;
            $last = $r;
        }

        return ['ok' => false, 'text' => '', 'error' => $last === null && $skipped === [] ? 'No AI service with a key is set up.' : self::ALL_FAILED, 'provider' => null, 'fell_back' => false, 'skipped' => $skipped];
    }

    /** Live state for the Settings tab: ready, or resting until a time because of quota / key / model / outage. @return array{state: string, until: ?int, code: ?string} */
    public static function status(int $companyId, string $provider): array
    {
        $rest = self::resting($companyId, $provider);

        return $rest === null ? ['state' => 'ready', 'until' => null, 'code' => null] : ['state' => 'resting', 'until' => $rest['until'], 'code' => $rest['code']];
    }

    /** Let a service be tried again at once (the admin edited or tested it). */
    public static function clear(int $companyId, string $provider): void
    {
        Cache::forget(self::key($companyId, $provider));
    }

    private static function key(int $companyId, string $provider): string
    {
        return 'ai.rest.'.$companyId.'.'.$provider;
    }

    /** @return array{until: int, code: string}|null */
    private static function resting(int $companyId, string $provider): ?array
    {
        $v = Cache::get(self::key($companyId, $provider));

        return is_array($v) && ($v['until'] ?? 0) > time() ? $v : null;
    }

    private static function rest(int $companyId, string $provider, string $code, ?int $retryAfter): void
    {
        $seconds = $code === 'quota' && $retryAfter ? min(max($retryAfter, 30), 86400) : (self::REST[$code] ?? self::REST['down']) * 60;
        $first = self::resting($companyId, $provider) === null;
        Cache::put(self::key($companyId, $provider), ['until' => time() + $seconds, 'code' => $code], $seconds);
        if ($first) { // once per rest, not once per question
            try {
                app(ActivityLogger::class)->warning('AI service "'.$provider.'" is resting for '.round($seconds / 60).' min ('.$code.')', 'ai', ['provider' => $provider, 'code' => $code, 'company_id' => $companyId]);
            } catch (\Throwable) {
                // logging must never break an answer
            }
        }
    }
}
