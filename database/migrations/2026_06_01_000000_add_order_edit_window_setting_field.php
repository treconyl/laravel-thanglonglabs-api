<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Thêm cấu hình "thời gian cho phép khách sửa/hủy đơn" (phút) vào group "product-settings".
 * Production đã seed sẵn settings nên không reseed được — migration này upsert idempotent
 * theo slug, an toàn chạy lại nhiều lần.
 */
return new class extends Migration
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $fields = [
        [
            'name' => 'Thời gian cho phép sửa/hủy đơn (phút)',
            'slug' => 'order_edit_window_minutes',
            'type' => 'number',
            'options' => null,
            'value' => '20',
            'is_required' => true,
            'placeholder' => '20',
            'description' => 'Số phút kể từ khi tạo đơn mà khách được phép sửa ảnh/thông tin hoặc hủy đơn. Hết thời gian này đơn sẽ bị khóa.',
            'validation' => null,
            'attributes' => null,
            'order' => 6,
        ],
    ];

    public function up(): void
    {
        $groupId = DB::table('settings')->where('slug', 'product-settings')->value('id');

        if (! $groupId) {
            return;
        }

        foreach ($this->fields as $field) {
            $exists = DB::table('setting_fields')->where('slug', $field['slug'])->exists();
            if ($exists) {
                continue;
            }

            DB::table('setting_fields')->insert(array_merge($field, [
                'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 1]),
                'group_id' => $groupId,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }
    }

    public function down(): void
    {
        DB::table('setting_fields')
            ->where('slug', 'order_edit_window_minutes')
            ->delete();
    }
};
