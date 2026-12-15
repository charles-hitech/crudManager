<?php

namespace App\Support\Llm;

/** The AI services a company can pick in Settings. Models are only defaults: the company can type another one. */
final class LlmProviders
{
    /**
     * key_url / steps / key_hint / prefix / limits feed the "How to get the key" guide in Settings.
     * Sites change their screens, so the steps are short and the link goes straight to the key page.
     *
     * @return array<string, array{label: string, model: string, free: bool, url: string, note: string, key_url: string, key_hint: string, prefix: string, steps: list<string>, limits: string}>
     */
    public static function all(): array
    {
        return [
            'gemini' => [
                'label' => 'Google Gemini', 'model' => 'gemini-flash-latest', 'free' => true, 'url' => 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
                'note' => 'Free tier: key from Google AI Studio.',
                'key_url' => 'https://aistudio.google.com/apikey', 'key_hint' => 'AIza…', 'prefix' => 'AIza',
                'steps' => ['Sign in to Google AI Studio with a Google account.', 'Click "Create API key" (pick any project, or let it create one).', 'Copy the key (it starts with AIza) and paste it below.'],
                'limits' => 'Free: no card needed, limited requests per minute and per day. Google may use free-tier prompts to improve its products.',
            ],
            'groq' => [
                'label' => 'Groq', 'model' => 'llama-3.3-70b-versatile', 'free' => true, 'url' => 'https://api.groq.com/openai/v1/chat/completions',
                'note' => 'Free tier: key from console.groq.com (not the same as xAI Grok).',
                'key_url' => 'https://console.groq.com/keys', 'key_hint' => 'gsk_…', 'prefix' => 'gsk_',
                'steps' => ['Create a free account at console.groq.com (Google or email sign-in).', 'Open "API Keys" and click "Create API Key", give it a name.', 'Copy the key at once (it starts with gsk_; it is shown only one time) and paste it below.'],
                'limits' => 'Free: no card needed, limited requests and tokens per minute and per day.',
            ],
            'openai' => [
                'label' => 'OpenAI (ChatGPT)', 'model' => 'gpt-4o-mini', 'free' => false, 'url' => 'https://api.openai.com/v1/chat/completions',
                'note' => 'Paid API key (a ChatGPT subscription does not include API access).',
                'key_url' => 'https://platform.openai.com/api-keys', 'key_hint' => 'sk-…', 'prefix' => 'sk-',
                'steps' => ['Sign in at platform.openai.com (this is separate from the ChatGPT app).', 'Add a payment method / prepaid credit under Billing.', 'Open "API keys", click "Create new secret key", copy it (it starts with sk-) and paste it below.'],
                'limits' => 'Paid: charged per use. A ChatGPT Plus subscription does not give API access.',
            ],
            'xai' => [
                'label' => 'xAI Grok', 'model' => 'grok-3-mini', 'free' => false, 'url' => 'https://api.x.ai/v1/chat/completions',
                'note' => 'Paid API key from console.x.ai.',
                'key_url' => 'https://console.x.ai', 'key_hint' => 'xai-…', 'prefix' => 'xai-',
                'steps' => ['Sign in at console.x.ai.', 'Add credits under Billing.', 'Open "API Keys", create a key, copy it (it starts with xai-) and paste it below.'],
                'limits' => 'Paid: needs credits. An X / Grok app subscription does not give API access.',
            ],
            'claude' => [
                'label' => 'Anthropic Claude', 'model' => 'claude-haiku-5-5', 'free' => false, 'url' => '',
                'note' => 'Paid API key from console.anthropic.com (a Claude.ai subscription does not include API access).',
                'key_url' => 'https://console.anthropic.com/settings/keys', 'key_hint' => 'sk-ant-…', 'prefix' => 'sk-ant-',
                'steps' => ['Sign in at console.anthropic.com (this is separate from Claude.ai).', 'Add credits under Billing.', 'Open "API keys", click "Create Key", copy it (it starts with sk-ant-) and paste it below.'],
                'limits' => 'Paid: needs credits. A Claude Pro subscription does not give API access.',
            ],
        ];
    }

    public static function exists(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    public static function defaultModel(string $key): string
    {
        return self::all()[$key]['model'] ?? '';
    }

    public static function get(string $key): ?LlmProvider
    {
        $p = self::all()[$key] ?? null;
        if (! $p) {
            return null;
        }

        return $key === 'claude' ? new AnthropicProvider : new OpenAiCompatibleProvider($p['url']);
    }
}
