<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Thêm group "Thông tin công ty" + 3 field (tên / địa chỉ / điện thoại) in trên
 * hoá đơn bán hàng.
 *
 * Production chưa từng có các field này (SettingSeeder TRUNCATE nên không chạy
 * lại được) → hoá đơn in ra dòng "Địa chỉ:" trống trơn. Migration upsert theo
 * slug, an toàn chạy lại nhiều lần.
 *
 * Group cha bắt buộc phải có: admin UI chỉ render fields qua
 * group.children[].fields[], gắn field vào group parent_id = null là tab trống.
 */
return new class extends Migration
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $fields = [
        [
            'name' => 'Tên công ty',
            'slug' => 'company_name',
            'type' => 'text',
            'options' => null,
            'value' => null, // filled from config('company.legal_name') in up()
            'is_required' => true,
            'placeholder' => 'CÔNG TY TNHH ...',
            'description' => 'Tên công ty hiển thị trên hoá đơn',
            'validation' => '{"required":true,"string":true}',
            'attributes' => null,
            'order' => 1,
        ],
        [
            'name' => 'Địa chỉ',
            'slug' => 'company_address',
            'type' => 'text',
            'options' => null,
            'value' => null, // filled from config('company.address') in up()
            'is_required' => true,
            'placeholder' => 'Số nhà, đường, phường, quận, thành phố',
            'description' => 'Địa chỉ công ty hiển thị trên hoá đơn',
            'validation' => '{"required":true,"string":true}',
            'attributes' => null,
            'order' => 2,
        ],
        [
            'name' => 'Điện thoại',
            'slug' => 'company_phone',
            'type' => 'text',
            'options' => null,
            'value' => '',
            'is_required' => false,
            'placeholder' => 'VD: 0901234567',
            'description' => 'Số điện thoại công ty hiển thị trên hoá đơn (bỏ trống thì không in)',
            'validation' => '{"nullable":true,"string":true}',
            'attributes' => null,
            'order' => 3,
        ],
    ];

    public function up(): void
    {
        $parentId = DB::table('settings')->where('slug', 'company')->value('id');

        if (! $parentId) {
            $parentId = DB::table('settings')->insertGetId([
                'name' => 'Thông tin công ty',
                'slug' => 'company',
                'description' => 'Thông tin doanh nghiệp in trên chứng từ',
                'parent_id' => null,
                'order' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $groupId = DB::table('settings')->where('slug', 'company-info')->value('id');

        if ($groupId) {
            // Bản seed cũ tạo `company-info` ở cấp cao nhất → tab trống. Kéo về
            // làm group con để admin UI render được fields.
            DB::table('settings')
                ->where('id', $groupId)
                ->whereNull('parent_id')
                ->update(['parent_id' => $parentId, 'updated_at' => now()]);
        } else {
            $groupId = DB::table('settings')->insertGetId([
                'name' => 'Thông tin trên hoá đơn',
                'slug' => 'company-info',
                'description' => 'Thông tin in trên hoá đơn bán hàng',
                'parent_id' => $parentId,
                'order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ($this->fields as $field) {
            if ($field['slug'] === 'company_name') {
                $field['value'] = config('company.legal_name');
            }
            if ($field['slug'] === 'company_address') {
                $field['value'] = config('company.address');
            }
            if (DB::table('setting_fields')->where('slug', $field['slug'])->exists()) {
                continue;
            }

            DB::table('setting_fields')->insert(array_merge($field, [
                'group_id' => $groupId,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }

        // get_setting_from_cache() dùng Cache::rememberForever — không xoá thì
        // field mới vẫn đọc ra rỗng, hoá đơn tiếp tục thiếu địa chỉ.
        forget_settings_cache();
    }

    public function down(): void
    {
        DB::table('setting_fields')
            ->whereIn('slug', ['company_name', 'company_address', 'company_phone'])
            ->delete();

        DB::table('settings')->where('slug', 'company-info')->delete();
        DB::table('settings')->where('slug', 'company')->delete();

        forget_settings_cache();
    }
};
