<?php

/**
 * Hai công tắc bật/tắt đồng bộ sản phẩm, đọc từ trang Cài đặt.
 *
 * Trước khi có chúng, cách duy nhất để ngừng đồng bộ là sửa `.env` trên máy chủ — người
 * vận hành không làm được, và cờ gần nhất trong tầm tay (`ACCOUNTANT_SYNC_ENABLED`) gác
 * CẢ đồng bộ đơn hàng lẫn khách hàng, tắt nó là đơn ngừng vào sổ kế toán.
 *
 * Ba thứ có thể hỏng, cả ba đều im lặng:
 *
 *  1. CHỌN "TẮT" MÀ KHÔNG TẮT ĐƯỢC. `'false'` là chuỗi khác rỗng nhưng `empty('false')`
 *     là TRUE — provider nào kiểm bằng `empty()` sẽ coi "Tắt" là "chưa khai" rồi rơi về
 *     mặc định BẬT. Người vận hành gạt công tắc, màn hình lưu xong, mà không có gì đổi.
 *  2. TẮT NHẦM CẢ ĐƠN HÀNG. Công tắc sản phẩm phải không đụng tới `enabled`.
 *  3. Ô RỖNG LÀM CHẾT TÍNH NĂNG. Xoá trắng ô phải rơi về `.env`, không được hiểu là "Tắt".
 */

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Providers\AccountantSyncSettingsServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.accountant_sync.enabled' => true,
        'services.accountant_sync.item_auto_push' => true,
        'services.accountant_sync.endpoint' => 'https://ketoan.test/api/order-sync',
        'services.accountant_sync.item_endpoint' => null,
        'services.accountant_sync.token' => 'secret-hai-chieu',
    ]);

    Http::fake(['*' => Http::response(['status' => true, 'message' => 'ok', 'result' => []], 200)]);
});

/**
 * Ghi thẳng một ô cài đặt rồi xoá cache — `insert()` qua Query Builder không chạm model
 * nên hook `saved()` xoá cache không nổ, và cache `settings` là `rememberForever`.
 */
function toggleSetting(string $slug, ?string $value): void
{
    $groupId = DB::table('settings')->insertGetId([
        'parent_id' => null,
        'name' => 'Đồng bộ sản phẩm sang kế toán',
        'slug' => 'accountant-product-sync-'.$slug,
        'order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('setting_fields')->insert([
        'group_id' => $groupId,
        'name' => $slug,
        'slug' => $slug,
        'type' => 'select',
        'options' => json_encode(['true' => 'Bật', 'false' => 'Tắt']),
        'value' => $value,
        'is_required' => false,
        'order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    forget_settings_cache();
    app(AccountantSyncSettingsServiceProvider::class, ['app' => app()])->apply();
}

/**
 * `users.username` là NOT NULL nên `User::factory()` trần ngã ngay — dựng tay.
 * Tên hàm cố ý khác `itemSyncStaff()` của file bên cạnh: Pest nạp mọi file test trong
 * cùng một process, trùng tên hàm là fatal error.
 */
/**
 * Sản phẩm mẫu + payload form. CỐ Ý không mượn `itemSyncProduct()` của file bên cạnh: file
 * test phải chạy được MỘT MÌNH, nếu không thì mọi lượt `--filter` vào riêng nó đều đỏ oan
 * và ai đó sẽ "sửa" bằng cách nới chính bài test.
 *
 * Bốn cột FK của `products` đều NOT NULL nên phải dựng đủ bốn danh mục.
 */
function toggleSampleProduct(string $code = 'SAN-CO'): Product
{
    return Product::query()->create([
        'product_category_id' => ProductCategory::query()->firstOrCreate(['code' => 'ALBUM'], ['name' => 'ALBUM', 'is_active' => true])->id,
        'face_type_id' => FaceType::query()->firstOrCreate(['code' => '4K'], ['name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->firstOrCreate(['code' => 'HK'], ['name' => 'Hop kim', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->firstOrCreate(['code' => 'VN'], ['name' => 'Vien nhua', 'is_active' => true])->id,
        'code' => $code,
        'name' => 'San pham '.$code,
        'width_cm' => 60,
        'height_cm' => 90,
        'price' => 450000,
        'quantity' => 4,
        'display_sizes' => [['width_cm' => 60, 'height_cm' => 90, 'quantity' => 4]],
        'extra_image_price' => 0,
        'is_active' => true,
    ]);
}

/**
 * @return array<string, mixed>
 */
function toggleFormPayload(Product $sample): array
{
    return [
        'code' => 'AP60904KMVB',
        'name' => '60x90 4KM Vien Bac',
        'product_category_id' => $sample->product_category_id,
        'face_type_id' => $sample->face_type_id,
        'frame_group_id' => $sample->frame_group_id,
        'frame_type_id' => $sample->frame_type_id,
        'width_cm' => 60,
        'height_cm' => 90,
        'price' => 450000,
        'quantity' => 4,
        'extra_image_price' => 0,
        'is_active' => true,
    ];
}

function toggleStaff(): User
{
    return User::query()->create([
        'name' => 'Nhan su cong tac',
        'username' => 'accountant-toggle-admin',
        'email' => 'accountant-toggle@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
    ]);
}

it('🚨 chọn "Tắt" thì TẮT THẬT — `false` không phải ô rỗng', function () {
    // empty('false') là TRUE. Provider nào kiểm bằng empty() sẽ coi đây là "chưa khai"
    // rồi rơi về mặc định BẬT, tức công tắc gạt xong mà không tắt được gì.
    toggleSetting('accountant_item_auto_push', 'false');

    expect(config('services.accountant_sync.item_auto_push'))->toBeFalse();
});

it('🚨 giá trị "0" cũng phải TẮT được — đây mới là chỗ empty() cắn', function () {
    // `empty('false')` là FALSE nên bài trên KHÔNG bắt được lỗi dùng `empty()`; `empty('0')`
    // mới là TRUE. Ô select hôm nay lưu 'true'/'false', nhưng đổi options sang 1/0 là chuyện
    // một dòng migration — và lúc đó công tắc gạt sang Tắt sẽ im lặng không tắt gì.
    toggleSetting('accountant_item_auto_push', '0');

    expect(config('services.accountant_sync.item_auto_push'))->toBeFalse();
});

it('chọn "Bật" thì bật', function () {
    config(['services.accountant_sync.item_auto_push' => false]);
    toggleSetting('accountant_item_auto_push', 'true');

    expect(config('services.accountant_sync.item_auto_push'))->toBeTrue();
});

it('ô RỖNG rơi về .env chứ không bị hiểu thành Tắt', function () {
    toggleSetting('accountant_item_auto_push', '');

    expect(config('services.accountant_sync.item_auto_push'))->toBeTrue();
});

it('giá trị lạ thì BỎ QUA, giữ nguyên .env — không âm thầm hiểu thành Tắt', function () {
    toggleSetting('accountant_item_auto_push', 'xin chao');

    expect(config('services.accountant_sync.item_auto_push'))->toBeTrue();
});

it('công tắc lịch mỗi giờ đọc được từ cài đặt', function () {
    config(['services.accountant_sync.hourly_item_push' => false]);
    toggleSetting('accountant_item_hourly_push', 'true');

    expect(config('services.accountant_sync.hourly_item_push'))->toBeTrue();
});

it('tắt công tắc sản phẩm thì hook im lặng', function () {
    // 🚨 PHẢI đi qua endpoint thật. Gọi `Product::create()` trần thì hook trong controller
    // không chạy, `assertNothingSent()` xanh mà chẳng canh gì (bẫy #34).
    $sample = toggleSampleProduct();
    Sanctum::actingAs(toggleStaff());
    toggleSetting('accountant_item_auto_push', 'false');

    $this->postJson('/api/v1/admin/products', toggleFormPayload($sample))->assertOk();

    Http::assertNothingSent();
});

it('công tắc BẬT thì hook vẫn đẩy — chốt chống test xanh giả', function () {
    // Bài trên chỉ có nghĩa khi bài này đỏ lúc hook bị hỏng vì lý do khác.
    $sample = toggleSampleProduct();
    Sanctum::actingAs(toggleStaff());
    toggleSetting('accountant_item_auto_push', 'true');

    $this->postJson('/api/v1/admin/products', toggleFormPayload($sample))->assertOk();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/item-sync'));
});

it('🚨 tắt công tắc sản phẩm KHÔNG đụng tới cờ chung của đơn hàng và khách hàng', function () {
    // Nếu ai đó "đơn giản hoá" bằng cách cho ô này ghi đè `enabled`, đơn hàng ngừng vào sổ
    // kế toán — hỏng nặng hơn nhiều lần thứ định sửa.
    toggleSetting('accountant_item_auto_push', 'false');

    expect(config('services.accountant_sync.enabled'))->toBeTrue()
        ->and(config('services.accountant_sync.item_auto_push'))->toBeFalse();
});

it('migration dựng đủ hai ô và chạy lại không đẻ thêm', function () {
    $migration = require database_path('migrations/2026_09_08_000000_add_accountant_product_sync_setting_fields.php');

    DB::table('settings')->insert([
        'parent_id' => null, 'name' => 'Quy trình tự động', 'slug' => 'system-settings',
        'order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $migration->up();
    $migration->up();

    $slugs = ['accountant_item_auto_push', 'accountant_item_hourly_push'];

    expect(DB::table('setting_fields')->whereIn('slug', $slugs)->count())->toBe(2)
        ->and(DB::table('settings')->where('slug', 'accountant-product-sync')->count())->toBe(1);

    // Giá trị bê nguyên từ config đang chạy: bật/tắt không đổi sau khi chạy migration.
    expect(DB::table('setting_fields')->where('slug', 'accountant_item_auto_push')->value('value'))->toBe('true');
});

it('🚨 migration xoá cache settings, nếu không ô mới KHÔNG BAO GIỜ hiện ra', function () {
    // `insert()` qua Query Builder không chạm model nên hook `saved()` không nổ, mà cache
    // `settings` là `rememberForever` — quên xoá là ô mới vô hình vĩnh viễn, không lỗi nào.
    DB::table('settings')->insert([
        'parent_id' => null, 'name' => 'Quy trình tự động', 'slug' => 'system-settings',
        'order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Hâm nóng cache TRƯỚC khi migration chạy, đúng như production đang chạy.
    get_settings_from_cache();

    (require database_path('migrations/2026_09_08_000000_add_accountant_product_sync_setting_fields.php'))->up();

    expect(get_settings_from_cache())->toHaveKey('accountant_item_auto_push');
});

it('migration KHÔNG làm chết artisan migrate khi thiếu nhóm cha', function () {
    $migration = require database_path('migrations/2026_09_08_000000_add_accountant_product_sync_setting_fields.php');

    $migration->up();

    expect(DB::table('setting_fields')->where('slug', 'accountant_item_auto_push')->exists())->toBeFalse();
});
