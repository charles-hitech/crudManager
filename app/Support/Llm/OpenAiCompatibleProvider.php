<?php

namespace App\Support\Llm;

use Illuminate\Support\Facades\Http;

/** The "chat/completions" format used by OpenAI, Groq, xAI Grok and Google Gemini's compatibility endpoint. */
final class OpenAiCompatibleProvider implements LlmProvider
{
    public function __construct(private readonly string $url) {}

    public function models(string $apiKey): array
    {
        try {
            $res = Http::withToken($apiKey)->timeout(15)->acceptJson()->get(str_replace('/chat/completions', '/models', $this->url));
        } catch (\Throwable) {
            return ['ok' => false, 'models' => [], 'error' => 'The AI service could not be reached.'];
        }
        if (! $res->successful()) {
            return ['ok' => false, 'models' => [], 'error' => LlmResult::fromStatus($res->status())['error']];
        }

        return ['ok' => true, 'models' => LlmResult::chatModels((array) $res->json('data', [])), 'error' => null];
    }

    public function chat(string $apiKey, string $model, string $system, array $messages, int $maxTokens = 400): array
    {
        try {
            $res = Http::withToken($apiKey)->timeout(15)->acceptJson()->post($this->url, [
                'model' => $model,
                'max_tokens' => $maxTokens,
                'temperature' => 0.3,
                'messages' => array_merge([['role' => 'system', 'content' => $system]], $messages),
            ]);
        } catch (\Throwable) {
            return LlmResult::fail('The AI service could not be reached.');
        }
        if (! $res->successful()) {
            return LlmResult::fromStatus($res->status(), LlmResult::retryAfter($res->header('Retry-After') ?: null), LlmResult::detail($res, $apiKey));
        }
        $text = trim((string) $res->json('choices.0.message.content', ''));

        return $text === '' ? LlmResult::fail('The AI gave an empty answer.') : LlmResult::ok($text);
    }
}
