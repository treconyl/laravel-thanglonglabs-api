<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Migration đổi cài đặt AI sang GPT chỉ chạy được khi group đã tồn tại (production
 * đã seed sẵn). Test dựng lại đúng bối cảnh đó rồi gọi tay `up()`.
 */
function runAiSettingsMigration(): void
{
    $migration = require base_path('database/migrations/2026_08_13_000000_switch_ai_chatbot_settings_to_openai.php');

    $migration->up();
}

function seedLegacyOllamaSettings(): int
{
    $groupId = DB::table('settings')->insertGetId([
        'name' => 'AI Chatbot',
        'slug' => 'ai-chatbot-settings',
        'description' => 'Cấu hình tự động trả lời bằng AI',
        'parent_id' => null,
        'order' => 2,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $legacy = [
        ['slug' => 'ai_ollama_base_url', 'value' => 'http://ollama.test:11434', 'order' => 1],
        ['slug' => 'ai_ollama_model', 'value' => 'gemma2:9b', 'order' => 2],
        ['slug' => 'ai_ollama_timeout', 'value' => '90', 'order' => 3],
        ['slug' => 'ai_system_prompt', 'value' => 'Kịch bản admin đã sửa tay', 'order' => 4],
        ['slug' => 'ai_ollama_keep_alive', 'value' => '24h', 'order' => 5],
        ['slug' => 'ai_knowledge_base', 'value' => 'Quy tắc khung LT4', 'order' => 6],
    ];

    foreach ($legacy as $field) {
        DB::table('setting_fields')->insert([
            'group_id' => $groupId,
            'name' => $field['slug'],
            'slug' => $field['slug'],
            'type' => 'text',
            'value' => $field['value'],
            'is_required' => true,
            'order' => $field['order'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return $groupId;
}

it('thêm trường cấu hình GPT và dọn trường riêng của Ollama', function () {
    $groupId = seedLegacyOllamaSettings();

    runAiSettingsMigration();

    $fields = DB::table('setting_fields')->pluck('value', 'slug');

    expect($fields)->toHaveKeys(['ai_openai_api_key', 'ai_openai_model', 'ai_openai_base_url'])
        ->and($fields['ai_openai_api_key'])->toBe('')
        ->and($fields['ai_openai_model'])->toBe('gpt-4o-mini')
        ->and($fields['ai_openai_base_url'])->toBe('https://api.openai.com/v1')
        // Timeout đổi slug nhưng GIỮ giá trị admin đã nhập.
        ->and($fields['ai_timeout'])->toBe('90')
        ->and($fields)->not->toHaveKey('ai_ollama_timeout')
        ->and($fields)->not->toHaveKey('ai_ollama_base_url')
        ->and($fields)->not->toHaveKey('ai_ollama_model')
        ->and($fields)->not->toHaveKey('ai_ollama_keep_alive')
        // Kịch bản + knowledge base admin đã nhập phải còn nguyên.
        ->and($fields['ai_system_prompt'])->toBe('Kịch bản admin đã sửa tay')
        ->and($fields['ai_knowledge_base'])->toBe('Quy tắc khung LT4');

    expect(DB::table('setting_fields')->where('slug', 'ai_openai_api_key')->value('group_id'))
        ->toBe($groupId);
});

it('chạy lại migration không nhân đôi trường và không ghi đè key đã nhập', function () {
    seedLegacyOllamaSettings();

    runAiSettingsMigration();

    DB::table('setting_fields')->where('slug', 'ai_openai_api_key')->update(['value' => 'sk-da-nhap']);

    runAiSettingsMigration();

    expect(DB::table('setting_fields')->where('slug', 'ai_openai_api_key')->count())->toBe(1)
        ->and(DB::table('setting_fields')->where('slug', 'ai_openai_api_key')->value('value'))->toBe('sk-da-nhap');
});
