<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Admin UI render setting fields qua sub-group (group.children[].fields[]) chứ không
 * render fields gắn thẳng vào group cha. Migration backfill trước đã gắn
 * `order_edit_window_minutes` vào group cha "product-settings" nên tab "Sản phẩm"
 * trống. Migration này tạo sub-group "Quy tắc đơn hàng" (idempotent theo slug) rồi
 * reassign field về sub-group đó.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parentId = DB::table('settings')->where('slug', 'product-settings')->value('id');

        if (! $parentId) {
            return;
        }

        $subGroupId = DB::table('settings')->where('slug', 'product-order-rules')->value('id');

        if (! $subGroupId) {
            $subGroupId = DB::table('settings')->insertGetId([
                'parent_id' => $parentId,
                'name' => 'Quy tắc đơn hàng',
                'slug' => 'product-order-rules',
                'description' => 'Cấu hình quy tắc khách thao tác trên đơn (sửa, hủy).',
                'order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('setting_fields')
            ->where('slug', 'order_edit_window_minutes')
            ->update([
                'group_id' => $subGroupId,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        $parentId = DB::table('settings')->where('slug', 'product-settings')->value('id');

        if ($parentId) {
            DB::table('setting_fields')
                ->where('slug', 'order_edit_window_minutes')
                ->update([
                    'group_id' => $parentId,
                    'updated_at' => now(),
                ]);
        }

        DB::table('settings')->where('slug', 'product-order-rules')->delete();
    }
};
