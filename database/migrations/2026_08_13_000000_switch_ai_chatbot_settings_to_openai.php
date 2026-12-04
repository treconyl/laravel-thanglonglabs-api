<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Chuyển AI chatbot từ Ollama (qua ZeroTier) sang GPT (OpenAI API).
 *
 * - Thêm 3 trường cấu hình GPT vào group "ai-chatbot-settings".
 * - Đổi `ai_ollama_timeout` → `ai_timeout` (giữ nguyên giá trị admin đã nhập).
 * - Xoá các trường chỉ Ollama mới dùng (base url, model, keep alive VRAM).
 *
 * Production đã seed sẵn settings nên không reseed được — migration idempotent
 * theo slug, an toàn chạy lại nhiều lần.
 */
return new class extends Migration
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $openAiFields = [
        [
            'name' => 'OpenAI API Key',
            'slug' => 'ai_openai_api_key',
            'type' => 'text',
            'options' => null,
            'value' => '',
            'is_required' => true,
            'placeholder' => 'sk-...',
            'description' => 'API key lấy tại platform.openai.com. Lưu thẳng trong DB, không cần sửa .env.',
            'validation' => null,
            'attributes' => null,
            'order' => 1,
        ],
        [
            'name' => 'Model GPT',
            'slug' => 'ai_openai_model',
            'type' => 'text',
            'options' => null,
            'value' => 'gpt-4o-mini',
            'is_required' => true,
            'placeholder' => 'gpt-4o-mini',
            'description' => 'Tên model dùng để trả lời khách. gpt-4o-mini rẻ và đủ tốt cho tư vấn; đổi sang model mạnh hơn nếu cần.',
            'validation' => null,
            'attributes' => null,
            'order' => 2,
        ],
        [
            'name' => 'Base URL',
            'slug' => 'ai_openai_base_url',
            'type' => 'text',
            'options' => null,
            'value' => 'https://api.openai.com/v1',
            'is_required' => true,
            'placeholder' => 'https://api.openai.com/v1',
            'description' => 'Chỉ đổi khi dùng proxy hoặc dịch vụ tương thích OpenAI. Mặc định giữ nguyên.',
            'validation' => null,
            'attributes' => null,
            'order' => 3,
        ],
    ];

    public function up(): void
    {
        $groupId = DB::table('settings')->where('slug', 'ai-chatbot-settings')->value('id');

        if (! $groupId) {
            return;
        }

        foreach ($this->openAiFields as $field) {
            if (DB::table('setting_fields')->where('slug', $field['slug'])->exists()) {
                continue;
            }

            DB::table('setting_fields')->insert(array_merge($field, [
                'validation' => json_encode(['required' => true, 'string' => true]),
                'group_id' => $groupId,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }

        // Timeout dùng chung cho mọi provider — đổi tên slug, giữ giá trị admin đã nhập.
        DB::table('setting_fields')->where('slug', 'ai_ollama_timeout')->update([
            'slug' => 'ai_timeout',
            'name' => 'API Timeout (giây)',
            'description' => 'Thời gian chờ tối đa phản hồi từ GPT',
            'order' => 4,
            'updated_at' => now(),
        ]);

        DB::table('setting_fields')->where('slug', 'ai_system_prompt')->update(['order' => 5, 'updated_at' => now()]);
        DB::table('setting_fields')->where('slug', 'ai_knowledge_base')->update(['order' => 6, 'updated_at' => now()]);

        // Chỉ Ollama mới cần — bỏ để admin khỏi nhầm.
        DB::table('setting_fields')
            ->whereIn('slug', ['ai_ollama_base_url', 'ai_ollama_model', 'ai_ollama_keep_alive'])
            ->delete();
    }

    public function down(): void
    {
        $groupId = DB::table('settings')->where('slug', 'ai-chatbot-settings')->value('id');

        if (! $groupId) {
            return;
        }

        DB::table('setting_fields')
            ->whereIn('slug', ['ai_openai_api_key', 'ai_openai_model', 'ai_openai_base_url'])
            ->delete();

        DB::table('setting_fields')->where('slug', 'ai_timeout')->update([
            'slug' => 'ai_ollama_timeout',
            'name' => 'API Timeout (giây)',
            'description' => 'Thời gian chờ tối đa phản hồi từ Ollama',
            'order' => 3,
            'updated_at' => now(),
        ]);

        $restored = [
            [
                'name' => 'Base URL Ollama',
                'slug' => 'ai_ollama_base_url',
                'type' => 'text',
                'options' => null,
                'value' => 'http://127.0.0.1:11434',
                'is_required' => true,
                'placeholder' => 'http://127.0.0.1:11434',
                'description' => 'URL kết nối tới Ollama instance',
                'validation' => json_encode(['required' => true, 'string' => true]),
                'attributes' => null,
                'order' => 1,
            ],
            [
                'name' => 'Model Name',
                'slug' => 'ai_ollama_model',
                'type' => 'text',
                'options' => null,
                'value' => 'gemma2:9b',
                'is_required' => true,
                'placeholder' => 'Ví dụ: qwen2, llama3, gemma2',
                'description' => 'Tên model đã download trên máy chủ Ollama',
                'validation' => json_encode(['required' => true, 'string' => true]),
                'attributes' => null,
                'order' => 2,
            ],
            [
                'name' => 'Keep Alive (VRAM)',
                'slug' => 'ai_ollama_keep_alive',
                'type' => 'text',
                'options' => null,
                'value' => '24h',
                'is_required' => true,
                'placeholder' => '24h, 5m, -1',
                'description' => 'Thời gian lưu trữ Model trên VRAM. (VD: 24h, -1 = vĩnh viễn)',
                'validation' => json_encode(['required' => true, 'string' => true]),
                'attributes' => null,
                'order' => 5,
            ],
        ];

        foreach ($restored as $field) {
            if (DB::table('setting_fields')->where('slug', $field['slug'])->exists()) {
                continue;
            }

            DB::table('setting_fields')->insert(array_merge($field, [
                'group_id' => $groupId,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }
    }
};
