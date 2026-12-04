<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Log;
use Modules\Admin\Models\SettingField;

/**
 * GPT connection settings for the OpenAI-compatible `/chat/completions` callers
 * (admin AI product commands, mobile ops AI chat). Admin settings win over config/.env.
 */
class OpenAiChatClient
{
    private const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    private const DEFAULT_MODEL = 'gpt-4o-mini';

    /**
     * @return array{api_key: string, base_url: string, model: string, timeout: int}|null
     */
    public function resolveConfig(): ?array
    {
        $settings = SettingField::query()
            ->whereIn('slug', ['ai_openai_api_key', 'ai_openai_base_url', 'ai_openai_model', 'ai_timeout'])
            ->pluck('value', 'slug');

        $apiKey = trim((string) ($settings['ai_openai_api_key'] ?? '')) ?: (string) config('services.openai.api_key');
        if ($apiKey === '') {
            Log::warning('[OpenAiChatClient] Chưa cấu hình OpenAI API Key trong cài đặt AI Chatbot.');

            return null;
        }

        $baseUrl = trim((string) ($settings['ai_openai_base_url'] ?? ''))
            ?: (string) config('services.openai.base_url', self::DEFAULT_BASE_URL);

        $model = trim((string) ($settings['ai_openai_model'] ?? ''))
            ?: (string) config('services.openai.model', self::DEFAULT_MODEL);

        $timeout = (int) ($settings['ai_timeout'] ?? 0) ?: (int) config('services.openai.timeout', 60);

        return [
            'api_key' => $apiKey,
            'base_url' => $baseUrl ?: self::DEFAULT_BASE_URL,
            'model' => $model ?: self::DEFAULT_MODEL,
            'timeout' => $timeout > 0 ? $timeout : 60,
        ];
    }
}
