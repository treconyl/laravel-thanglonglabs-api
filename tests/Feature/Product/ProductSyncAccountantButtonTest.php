<?php

/**
 * NÚT "Đồng bộ kế toán" trên màn Sản phẩm — `POST /v1/admin/products/sync-accountant`.
 *
 * Đẩy CẢ danh mục vật tư sang phần mềm kế toán trong một cú bấm. Cú bấm đó vừa GHI ĐÈ tên /
 * giá bán / nhóm vật tư của mặt hàng trùng mã trong sổ kế toán THẬT, vừa TẮT những mã kế toán
 * đang có mà bên in ảnh không còn bán — và không có nút hoàn tác. Bốn thứ phải khoá lại:
 *
 *  1. QUYỀN. Nhóm route `/v1/admin` chỉ có `auth:sanctum`, token của khách hàng thường vẫn lọt
 *     qua tầng auth. Nhóm route product lại KHÔNG có route nào gác quyền cả, nên thiếu
 *     `admin.permission:update-product` là ai cũng tự châm được một lượt sửa 2.177 dòng.
 *  2. DANH SÁCH BỊ GHI ĐÈ và DANH SÁCH BỊ TẮT phải về tới màn hình, không chỉ con số đếm —
 *     đây là lý do endpoint chạy đồng bộ chứ không đẩy vào queue.
 *  3. HAI PHA TÁCH BẠCH. `deactivate_missing` chỉ được đi cùng lượt mang TRỌN danh mục; kèm
 *     nó vào một lô 200 dòng là ra lệnh tắt phần còn lại.
 *  4. Cùng TẬP SẢN PHẨM với lịch `product:push-accountant`.
 */

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const PRODUCT_SYNC_URL = '/api/v1/admin/products/sync-accountant';

beforeEach(function () {
    config([
        'services.accountant_sync.enabled' => true,
        'services.accountant_sync.endpoint' => 'https://ketoan.test/api/order-sync',
        'services.accountant_sync.item_endpoint' => null,
        'services.accountant_sync.token' => 'secret-hai-chieu',
        'services.accountant_sync.token_header' => 'X-WORKSHOP-TOKEN',
    ]);
});

function btnUser(string $suffix, string $isStaff = User::IS_USER): User
{
    return User::forceCreate([
        'name' => 'Nguoi '.$suffix,
        'username' => 'btn-'.$suffix,
        'email' => 'btn-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
    ]);
}

/** Nhân sự nội bộ CÓ quyền `update-product`. */
function btnAdmin(): User
{
    $admin = btnUser('admin', User::IS_STAFF);
    $perm = Permission::query()->firstOrCreate(['key' => 'update-product'], ['name' => 'Chỉnh sửa Sản phẩm']);
    $role = Role::query()->create(['name' => 'admin-product-sync', 'description' => 't']);
    $role->permissions()->attach($perm->id);
    $admin->roles()->attach($role->id);

    return $admin->fresh();
}

function btnProduct(string $code, bool $isActive = true): Product
{
    $category = ProductCategory::query()->firstOrCreate(['code' => 'ALBUM'], ['name' => 'ALBUM', 'is_active' => true]);
    $faceType = FaceType::query()->firstOrCreate(['code' => '4K'], ['name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->firstOrCreate(['code' => 'HK'], ['name' => 'Hop kim', 'is_active' => true]);
    $frameType = FrameType::query()->firstOrCreate(['code' => 'VN'], ['name' => 'Vien nhua', 'is_active' => true]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => $code,
        'name' => 'San pham '.$code,
        'width_cm' => 60,
        'height_cm' => 90,
        'price' => 450000,
        'quantity' => 4,
        'display_sizes' => [['width_cm' => 60, 'height_cm' => 90, 'quantity' => 4]],
        'extra_image_price' => 0,
        'is_active' => $isActive,
    ]);
}

/**
 * Kế toán trả lời theo ĐÚNG hợp đồng dây, và trả `deactivated` CHỈ ở lượt có cờ tắt-mã-thừa —
 * đúng như bên kế toán sẽ làm. Fake mà trả `deactivated` cho mọi lượt thì test không phân biệt
 * được endpoint đọc nhóm đó từ pha nào.
 */
function fakeBtnItemSync(array $result = [], int $status = 200, bool $honoursDeactivateMissing = true): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();

    Http::fake(['ketoan.test/*' => function ($request) use ($result, $status, $honoursDeactivateMissing) {
        $sweeping = ($request->data()['deactivate_missing'] ?? false) === true;

        return Http::response([
            'status' => $status === 200,
            'message' => 'ok',
            'result' => array_merge([
                'dry_run' => (bool) ($request->data()['dry_run'] ?? false),
                // Phản chiếu cờ tắt-mã-thừa. Kế toán trả GIÁ TRỊ ĐÃ DÙNG, và đó là bằng
                // chứng duy nhất bên đẩy có để biết lượt quét đã chạy — cờ có thể bị hạ
                // ngay tại bên gửi (payload không phủ trọn danh mục) hoặc bị `validated()`
                // bên nhận nuốt (bẫy #20), cả hai đều trả HTTP 200 và `deactivated: []`.
                'deactivate_missing' => $honoursDeactivateMissing && $sweeping,
                'created' => [],
                'updated' => $sweeping ? [] : ['AP60904KMVB'],
                'unchanged' => [],
                'overwritten' => $sweeping ? [] : [
                    ['code' => 'AP60904KMVB', 'changes' => [
                        'name' => ['from' => '60x90 4KM', 'to' => '60x90 4KM Vien Bac'],
                        'sale_price' => ['from' => 420000, 'to' => 450000],
                    ]],
                ],
                'filled' => [],
                'restored' => [],
                'deactivated' => $sweeping
                    ? [['code' => 'AP60904K-VB', 'name' => 'Hang cu', 'reason' => 'không còn trong danh sách đang bán']]
                    : [],
                'errors' => [],
            ], $result),
        ], $status);
    }]);
}

it('chưa đăng nhập thì KHÔNG gọi được', function () {
    Http::fake();

    $this->postJson(PRODUCT_SYNC_URL)->assertUnauthorized();

    Http::assertNothingSent();
});

it('token của KHÁCH HÀNG bị chặn — nhóm /v1/admin chỉ có auth:sanctum', function () {
    Http::fake();
    Sanctum::actingAs(btnUser('khach-thuong'));

    $this->postJson(PRODUCT_SYNC_URL)->assertForbidden();

    Http::assertNothingSent();
});

it('nhân sự KHÔNG có quyền update-product cũng bị chặn', function () {
    // Nhóm route product hiện không gác quyền ở bất kỳ route nào khác — đừng chép nếp đó sang
    // đây, đây là route sửa hàng nghìn dòng sổ kế toán.
    Http::fake();
    Sanctum::actingAs(btnUser('staff-tay-khong', User::IS_STAFF));

    $this->postJson(PRODUCT_SYNC_URL)->assertForbidden();

    Http::assertNothingSent();
});

it('trả về DANH SÁCH ô bị ghi đè theo đúng khuôn kế toán, không chỉ con số đếm', function () {
    btnProduct('AP60904KMVB');
    Sanctum::actingAs(btnAdmin());
    fakeBtnItemSync();

    $this->postJson(PRODUCT_SYNC_URL)
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.sent', 1)
        ->assertJsonPath('result.updated', ['AP60904KMVB'])
        ->assertJsonPath('result.overwritten.0.code', 'AP60904KMVB')
        // CẢ BỐN ô đều có thể bị đè, không riêng tên — làm phẳng thành {old,new} là modal chỉ
        // nói được "đã đổi tên" trong khi lượt đó vừa thay cả giá bán.
        ->assertJsonPath('result.overwritten.0.changes.name.to', '60x90 4KM Vien Bac')
        ->assertJsonPath('result.overwritten.0.changes.sale_price.from', '420000')
        ->assertJsonPath('result.overwritten.0.changes.sale_price.to', '450000')
        ->assertJsonPath('result.overwritten.0.fields', ['name', 'sale_price'])
        ->assertJsonPath('result.stopped_early', false);
});

it('FORWARD danh sách mã bị TẮT — nhóm quan trọng nhất của màn hình này', function () {
    // Không forward thì người bấm thấy "đã đồng bộ" và không bao giờ biết mã nào vừa bị lấy
    // ra khỏi ô chọn của kế toán.
    btnProduct('AP60904KMVB');
    Sanctum::actingAs(btnAdmin());
    fakeBtnItemSync();

    $this->postJson(PRODUCT_SYNC_URL)
        ->assertOk()
        ->assertJsonPath('result.swept', true)
        ->assertJsonPath('result.deactivated.0.code', 'AP60904K-VB')
        ->assertJsonPath('result.deactivated.0.reason', 'không còn trong danh sách đang bán')
        ->assertJsonPath('message', 'Đã đồng bộ 1 sản phẩm: ghi đè 1, điền thêm 0, tạo mới 0, giữ nguyên 0, TỪ CHỐI 0. TẮT 1 mã không còn bán.');
});

it('cờ tắt-mã-thừa bị NUỐT thì nút KHÔNG được báo "đã quét"', function () {
    // 🚨 Báo cáo SAI, không phải báo cáo rỗng. Lượt gọi vẫn HTTP 200 nên bản đầu đặt
    // `swept = true`, `deactivated = []`, và message không có chữ nào nói "CHƯA quét" —
    // người bấm đọc thành "đã quét, danh mục sạch" trong khi 144 mã chết còn nguyên.
    btnProduct('AP60904KMVB');
    Sanctum::actingAs(btnAdmin());
    fakeBtnItemSync(honoursDeactivateMissing: false);

    $response = $this->postJson(PRODUCT_SYNC_URL)
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('result.swept', false)
        ->assertJsonPath('result.deactivated', []);

    expect($response->json('message'))->toContain('CHƯA quét mã thừa');
});

it('cả danh mục vượt trần dòng thì nút NÓI RA, chứ không im lặng bỏ bước quét', function () {
    config(['services.accountant_sync.item_max_rows' => 1]);

    btnProduct('MA-1');
    btnProduct('MA-2');
    Sanctum::actingAs(btnAdmin());
    fakeBtnItemSync();

    $response = $this->postJson(PRODUCT_SYNC_URL)
        ->assertOk()
        ->assertJsonPath('result.swept', false);

    expect($response->json('message'))->toContain('CHƯA quét mã thừa')
        ->and(implode(' ', array_column($response->json('result.errors'), 'message')))
        ->toContain('2 sản phẩm đang bán');
});

it('PHA ĐẨY không bao giờ mang deactivate_missing — chỉ đúng MỘT lượt quét mang nó', function () {
    btnProduct('MA-1');
    btnProduct('MA-2');
    btnProduct('DA-TAT', isActive: false);
    Sanctum::actingAs(btnAdmin());
    fakeBtnItemSync();

    $this->postJson(PRODUCT_SYNC_URL)->assertOk();

    $pushes = [];
    $sweeps = [];

    foreach (Http::recorded() as [$request]) {
        if (($request->data()['deactivate_missing'] ?? false) === true) {
            $sweeps[] = $request->data();

            continue;
        }

        $pushes[] = $request->data();
    }

    expect($sweeps)->toHaveCount(1)
        ->and($pushes)->toHaveCount(1)
        // Nút này XIN GHI ĐÈ tường minh, và không phải chạy thử.
        ->and($pushes[0]['overwrite'])->toBeTrue()
        ->and($pushes[0]['dry_run'])->toBeFalse()
        // Lượt quét trao trọn danh mục đang bán, và VẪN xin đè: `items.is_active` là boolean
        // NOT NULL, nên bản kế toán nào gác thao tác ghi `is_active` sau câu hỏi "có được đè
        // không" sẽ nhận cờ tắt-mã-thừa rồi không tắt gì cả. Xem docblock `sweepMissing()`.
        ->and($sweeps[0]['overwrite'])->toBeTrue()
        ->and(array_column($sweeps[0]['products'], 'code'))->toBe(['MA-1', 'MA-2']);
});

it('kế toán sập thì báo thất bại và KHÔNG quét mã thừa', function () {
    btnProduct('AP60904KMVB');
    Sanctum::actingAs(btnAdmin());
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['ketoan.test/*' => Http::response(['status' => false, 'message' => 'toang'], 500)]);

    $this->postJson(PRODUCT_SYNC_URL)
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('result.swept', false)
        ->assertJsonPath('result.sent', 0)
        ->assertJsonPath('result.deactivated', []);

    foreach (Http::recorded() as [$request]) {
        expect($request->data()['deactivate_missing'])->toBeFalse();
    }
});

it('thiếu cấu hình token thì dừng, không gọi đi đâu cả', function () {
    config(['services.accountant_sync.token' => '']);
    btnProduct('AP60904KMVB');
    Sanctum::actingAs(btnAdmin());
    Http::fake();

    $this->postJson(PRODUCT_SYNC_URL)
        ->assertOk()
        ->assertJsonPath('status', false);

    Http::assertNothingSent();
});

it('đẩy đúng tập của lịch cron — bỏ sản phẩm đã ngừng bán', function () {
    btnProduct('DANG-BAN');
    btnProduct('DA-TAT', isActive: false);
    Sanctum::actingAs(btnAdmin());
    fakeBtnItemSync();

    $this->postJson(PRODUCT_SYNC_URL)
        ->assertOk()
        ->assertJsonPath('result.total', 1);

    foreach (Http::recorded() as [$request]) {
        expect(array_column($request->data()['products'], 'code'))->toBe(['DANG-BAN']);
    }
});
