<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Đưa hai công tắc của đồng bộ SẢN PHẨM → VẬT TƯ HÀNG HOÁ ra trang Cài đặt.
 *
 * Trước migration này, cách duy nhất để ngừng đồng bộ là sửa `.env` trên máy chủ rồi
 * `config:clear` — người vận hành không làm được, và làm sai một dòng là tắt nhầm cả
 * đồng bộ ĐƠN HÀNG (`ACCOUNTANT_SYNC_ENABLED` gác chung cả ba luồng).
 *
 * Hai ô, cố ý TÁCH RIÊNG vì tắt hai thứ khác nhau:
 *
 *   `accountant_item_auto_push`   — 6 hook trên màn Sản phẩm. Tắt là thêm/sửa/xoá sản
 *                                   phẩm không đẩy sang kế toán nữa; đơn hàng và khách
 *                                   hàng KHÔNG bị ảnh hưởng.
 *   `accountant_item_hourly_push` — lịch `product:push-accountant --apply` mỗi giờ. Đây
 *                                   là đường DUY NHẤT chạy tự động có TẮT MÃ THỪA, nên
 *                                   nó nguy hiểm hơn hẳn ô trên và mặc định là TẮT.
 *
 * GIÁ TRỊ ĐANG CHẠY ĐƯỢC BÊ NGUYÊN SANG (khuôn 2026_09_05_000100): `value` lấy từ
 * `config(...)` lúc chạy migration, nên bật/tắt hiện tại không đổi sau khi chạy.
 *
 * .env VẪN là van khẩn cấp: `AccountantSyncSettingsServiceProvider` chỉ đè khi ô có giá
 * trị; ô rỗng thì rơi về `env()` y như cũ.
 *
 * Idempotent theo slug; thiếu group cha thì `return` im lặng chứ không làm chết
 * `artisan migrate`.
 */
return new class extends Migration
{
    private const GROUP_SLUG = 'accountant-product-sync';

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $fields = [
        [
            'slug' => 'accountant_item_auto_push',
            'config' => 'services.accountant_sync.item_auto_push',
            'name' => 'Tự động đẩy khi thêm/sửa sản phẩm',
            'description' => 'Bật: mỗi lần thêm, sửa, xoá, bật/tắt bán, nhập Excel hoặc nhân đôi sản phẩm là danh mục vật tư bên kế toán được cập nhật ngay. Tắt: ngừng đẩy sản phẩm, ĐƠN HÀNG và KHÁCH HÀNG vẫn đồng bộ bình thường. Đường này chỉ đụng đúng mã vừa sửa, không bao giờ tắt mã nào.',
            'order' => 1,
        ],
        [
            'slug' => 'accountant_item_hourly_push',
            'config' => 'services.accountant_sync.hourly_item_push',
            'name' => 'Tự động đồng bộ cả danh mục mỗi giờ',
            'description' => 'Bật: mỗi giờ đẩy toàn bộ sản phẩm đang bán sang kế toán VÀ tắt những mã kế toán đang có mà bên này không còn bán. Đây là đường tự động DUY NHẤT có tắt mã — tắt không phải xoá, chứng từ cũ giữ nguyên, nhưng mã bị tắt là mã kế toán không lập được chứng từ mới cho tới khi có người bật tay lại. Bật rồi thì kế toán sửa tên/giá bên sổ sẽ bị đẩy đè lại trong vòng 60 phút.',
            'order' => 2,
        ],
    ];

    public function up(): void
    {
        $parentId = DB::table('settings')->where('slug', 'system-settings')->value('id');

        if (! $parentId) {
            return;
        }

        if (! DB::table('settings')->where('slug', self::GROUP_SLUG)->exists()) {
            DB::table('settings')->insert([
                'parent_id' => $parentId,
                'name' => 'Đồng bộ sản phẩm sang kế toán',
                'slug' => self::GROUP_SLUG,
                'description' => 'Đẩy danh mục sản phẩm sang mục "Vật tư, hàng hoá" của phần mềm kế toán. MỘT CHIỀU: mặt hàng kế toán tự tạo ở lại bên kế toán. Bên bán hàng là nguồn chuẩn của tên, giá bán, nhóm và trạng thái bán; đơn vị tính, tài khoản hạch toán, định mức tồn và quy đổi do kế toán tự khai và KHÔNG bao giờ bị ghi đè.',
                'order' => 5,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $groupId = DB::table('settings')->where('slug', self::GROUP_SLUG)->value('id');

        if (! $groupId) {
            return;
        }

        foreach ($this->fields as $field) {
            if (DB::table('setting_fields')->where('slug', $field['slug'])->exists()) {
                continue;
            }

            DB::table('setting_fields')->insert([
                'group_id' => $groupId,
                'name' => $field['name'],
                'slug' => $field['slug'],
                'type' => 'select',
                'options' => json_encode(['true' => 'Bật', 'false' => 'Tắt'], JSON_UNESCAPED_UNICODE),
                'value' => config($field['config']) ? 'true' : 'false',
                // Không ô nào "bắt buộc": bỏ trống là cố ý rơi về .env.
                'is_required' => false,
                'placeholder' => null,
                'description' => $field['description'],
                'validation' => null,
                'attributes' => null,
                'order' => $field['order'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // `insert()` thẳng qua Query Builder KHÔNG chạm model nên hook `saved()` xoá cache
        // không nổ; cache 'settings' là `rememberForever` nên không xoá tay ở đây thì ô mới
        // KHÔNG BAO GIỜ hiện ra.
        forget_settings_cache();
    }

    public function down(): void
    {
        DB::table('setting_fields')
            ->whereIn('slug', array_column($this->fields, 'slug'))
            ->delete();

        DB::table('settings')->where('slug', self::GROUP_SLUG)->delete();

        forget_settings_cache();
    }
};
