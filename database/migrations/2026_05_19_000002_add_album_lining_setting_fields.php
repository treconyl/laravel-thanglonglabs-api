<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Thêm cấu hình giá lót album + ngưỡng số tờ vào group "product-settings".
 * Production đã seed sẵn settings nên không reseed được — migration này
 * upsert idempotent theo slug, an toàn chạy lại nhiều lần.
 */
return new class extends Migration
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $fields = [
        [
            'name' => 'Giá lót album',
            'slug' => 'album_lining_price',
            'type' => 'number',
            'options' => null,
            'value' => '50000',
            'is_required' => true,
            'placeholder' => '50000',
            'description' => 'Giá phụ thu khi khách chọn lót album (chỉ áp dụng khi số tờ vượt ngưỡng)',
            'validation' => null,
            'attributes' => null,
            'order' => 4,
        ],
        [
            'name' => 'Số tờ tối thiểu để tính lót album',
            'slug' => 'album_lining_min_sheets',
            'type' => 'number',
            'options' => null,
            'value' => '15',
            'is_required' => true,
            'placeholder' => '15',
            'description' => 'Album có số ảnh upload LỚN HƠN giá trị này mới được chọn lót và bị tính phí lót',
            'validation' => null,
            'attributes' => null,
            'order' => 5,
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
                'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 0]),
                'group_id' => $groupId,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }
    }

    public function down(): void
    {
        DB::table('setting_fields')
            ->whereIn('slug', ['album_lining_price', 'album_lining_min_sheets'])
            ->delete();
    }
};
