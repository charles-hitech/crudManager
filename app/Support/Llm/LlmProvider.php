<?php

namespace App\Support\Llm;

/** One AI service the agent can ask. Never throws: a failure comes back as ok=false with a short, safe message. */
interface LlmProvider
{
    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages  the conversation, oldest first
     * @return array{ok: bool, text: string, error: ?string}
     */
    public function chat(string $apiKey, string $model, string $system, array $messages, int $maxTokens = 400): array;

    /**
     * The chat models this key can use right now (so the admin picks a real name instead of guessing one that was retired).
     *
     * @return array{ok: bool, models: list<string>, error: ?string}
     */
    public function models(string $apiKey): array;
}
