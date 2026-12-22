<?php

namespace App\Support\Llm;

use Illuminate\Http\Client\Response;

/**
 * Result arrays shared by the providers. Messages are generic on purpose: the provider's own error text is never passed on.
 * `code` tells the chain what to do next: quota (free limit used up), auth (key refused), model (unknown model), down (anything else).
 */
final class LlmResult
{
    /** @return array{ok: true, text: string, error: null, code: null, retry_after: null} */
    public static function ok(string $text): array
    {
        return ['ok' => true, 'text' => $text, 'error' => null, 'code' => null, 'retry_after' => null];
    }

    /**
     * `detail` is the provider's own reason, cleaned (key removed, short). Only the admin's Test button shows it;
     * the agent's users and the logs only ever see `error`.
     *
     * @return array{ok: false, text: '', error: string, code: string, retry_after: ?int, detail: string}
     */
    public static function fail(string $error, string $code = 'down', ?int $retryAfter = null, string $detail = ''): array
    {
        return ['ok' => false, 'text' => '', 'error' => $error, 'code' => $code, 'retry_after' => $retryAfter, 'detail' => $detail];
    }

    /** @return array{ok: false, text: '', error: string, code: string, retry_after: ?int, detail: string} */
    public static function fromStatus(int $status, ?int $retryAfter = null, string $detail = ''): array
    {
        return match (true) {
            $status === 401 || $status === 403 => self::fail('The AI key was refused. Check the key in Settings.', 'auth', null, $detail),
            $status === 404 => self::fail('The AI model was not found. Check the model name in Settings.', 'model', null, $detail),
            $status === 429 => self::fail('The AI is busy or its free limit is used up. Try again later.', 'quota', $retryAfter, $detail),
            $status >= 500 => self::fail('The AI service has a problem. Try again later.', 'down', null, $detail),
            default => self::fail('The AI request was not accepted (error '.$status.').', 'down', null, $detail),
        };
    }

    /** The provider's error message from a failed response: the key and token-like strings removed, one line, at most 220 characters. */
    public static function detail(Response $res, string $apiKey): string
    {
        $msg = $res->json('error.message') ?? $res->json('0.error.message') ?? $res->json('message') ?? (is_string($res->json('error')) ? $res->json('error') : null) ?? '';
        $msg = is_string($msg) ? $msg : '';
        if ($apiKey !== '') {
            $msg = str_replace($apiKey, '[key]', $msg);
        }
        $msg = preg_replace('/\b[A-Za-z0-9_\-]{28,}\b/', '[token]', $msg) ?? '';

        return mb_substr(trim(preg_replace('/\s+/', ' ', $msg) ?? ''), 0, 220);
    }

    /**
     * Model names from a provider's "list models" answer: Google prefixes names with "models/", and speech / image / embedding /
     * moderation models are left out because they cannot answer a text question.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    public static function chatModels(array $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            $id = preg_replace('#^models/#', '', (string) ($row['id'] ?? ''));
            if ($id !== '' && ! preg_match('/embed|tts|whisper|audio|image|imagen|veo|vision|guard|moderation|aqa|dall-e|transcribe|realtime|live|robotics|computer-use|search|orpheus|safeguard|prompt-guard|lyria|nano-banana/i', $id)) {
                $names[$id] = true;
            }
        }
        $names = array_keys($names);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return array_slice($names, 0, 80);
    }

    /** Seconds from a Retry-After header (numbers only; dates are ignored), or null. */
    public static function retryAfter(?string $header): ?int
    {
        return $header !== null && ctype_digit(trim($header)) ? (int) trim($header) : null;
    }
}
