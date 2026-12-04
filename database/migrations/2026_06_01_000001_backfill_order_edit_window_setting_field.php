<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Migration trước (2026_06_01_000000_add_order_edit_window_setting_field) phụ thuộc
 * vào sự tồn tại của settings group `product-settings`; trên prod group này chưa được
 * seed nên migration đó return sớm và không insert SettingField. Migration này backfill:
 * tạo group nếu thiếu rồi insert SettingField nếu thiếu — idempotent theo slug.
 */
return new class extends Migration
{
    public function up(): void
    {
        $groupId = DB::table('settings')->where('slug', 'product-settings')->value('id');

        if (! $groupId) {
            $groupId = DB::table('settings')->insertGetId([
                'name' => 'Sản phẩm',
                'slug' => 'product-settings',
                'description' => 'Cấu hình liên quan đến đơn hàng / sản phẩm.',
                'order' => 99,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $exists = DB::table('setting_fields')->where('slug', 'order_edit_window_minutes')->exists();
        if ($exists) {
            return;
        }

        DB::table('setting_fields')->insert([
            'group_id' => $groupId,
            'name' => 'Thời gian cho phép sửa/hủy đơn (phút)',
            'slug' => 'order_edit_window_minutes',
            'type' => 'number',
            'options' => null,
            'value' => '20',
            'is_required' => true,
            'placeholder' => '20',
            'description' => 'Số phút kể từ khi tạo đơn mà khách được phép sửa ảnh/thông tin hoặc hủy đơn. Hết thời gian này đơn sẽ bị khóa.',
            'validation' => json_encode(['required' => true, 'numeric' => true, 'min' => 1]),
            'attributes' => null,
            'order' => 6,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('setting_fields')
            ->where('slug', 'order_edit_window_minutes')
            ->delete();
    }
};
