<?php

namespace App\Support\Llm;

use Illuminate\Support\Facades\Http;

/** Claude, through the Anthropic Messages API. */
final class AnthropicProvider implements LlmProvider
{
    public function models(string $apiKey): array
    {
        try {
            $res = Http::withHeaders(['x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01'])->timeout(15)->acceptJson()->get('https://api.anthropic.com/v1/models', ['limit' => 100]);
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
            $res = Http::withHeaders(['x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01'])->timeout(15)->acceptJson()
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model,
                    'max_tokens' => $maxTokens,
                    'system' => $system,
                    'messages' => $messages,
                ]);
        } catch (\Throwable) {
            return LlmResult::fail('The AI service could not be reached.');
        }
        if (! $res->successful()) {
            return LlmResult::fromStatus($res->status(), LlmResult::retryAfter($res->header('retry-after') ?: null), LlmResult::detail($res, $apiKey));
        }
        $text = trim((string) $res->json('content.0.text', ''));

        return $text === '' ? LlmResult::fail('The AI gave an empty answer.') : LlmResult::ok($text);
    }
}
