<?php

/**
 * Đẩy danh mục sản phẩm sang kế toán — SERVICE và 6 HOOK ghi của màn Sản phẩm.
 *
 * Ba thứ tính năng này có thể làm hỏng, và cả ba đều hỏng trong im lặng:
 *
 *  1. GỬI NHẦM Ô. Payload chỉ được mang 7 khoá của hợp đồng dây. Lỡ mang thêm `uom` là xoá
 *     sạch 38 dòng đơn vị tính "Bộ" kế toán tự khai — đúng nết của cơ chế KÉO VỀ hiện tại.
 *  2. TẮT NHẦM MÃ. `deactivate_missing` đi kèm một lô con là ra lệnh tắt phần còn lại của
 *     danh mục; đo 08/09/2026 thì 42/144 mã thừa đang nằm trên chứng từ thật.
 *  3. CHẶN VIỆC LƯU. Kế toán sập mà admin không lưu được sản phẩm là hỏng nặng hơn không
 *     đồng bộ.
 *
 * ⚠️ MỌI test đụng luồng sync BẮT BUỘC `Http::fake()`. Repo này từng ghi 8 chứng từ rác vào
 * DB kế toán PRODUCTION vì một test không fake HTTP (`Tests\TestCase::setUp()` nay bật
 * `Http::preventStrayRequests()` làm lưới thứ hai).
 */

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Accountant\ProductPushService;
use App\Support\Xlsx\SimpleXlsxWorkbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.accountant_sync.enabled' => true,
        'services.accountant_sync.endpoint' => 'https://ketoan.test/api/order-sync',
        // `null` để mỗi lượt chạy đều đi qua `resolveEndpoint()` thật (suy /order-sync →
        // /item-sync), chứ không phải qua một hằng test tự khai.
        'services.accountant_sync.item_endpoint' => null,
        'services.accountant_sync.token' => 'secret-hai-chieu',
        'services.accountant_sync.token_header' => 'X-WORKSHOP-TOKEN',
    ]);

    fakeItemSync();
});

/**
 * Kế toán trả lời theo ĐÚNG hợp đồng dây `/api/item-sync`.
 *
 * 🚨 `Http::fake()` CỘNG DỒN stub và lượt khớp ĐẦU TIÊN thắng — gọi lại trong thân test KHÔNG
 * đè được stub đã dựng ở `beforeEach`, nó chỉ nằm im phía sau. Thay hẳn factory rồi bật lại
 * chốt chặn request lạ của `Tests\TestCase::setUp()`.
 *
 * Mặc định khai ĐỦ các nhóm của hợp đồng (kể cả nhóm rỗng): khoá vắng mặt và khoá rỗng là hai
 * chuyện khác nhau, và nhóm nào không ai fake thì không ai thấy nó biến mất.
 */
function fakeItemSync(array $result = [], int $status = 200, bool $honoursDeactivateMissing = true): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();

    Http::fake(['ketoan.test/*' => function ($request) use ($result, $status, $honoursDeactivateMissing) {
        return Http::response([
            'status' => $status === 200,
            'message' => 'ok',
            'result' => array_merge([
                // Phản chiếu lại đúng cờ nhận được — đây là hợp đồng mà `confirmedDryRun()`
                // và `confirmedDeactivateMissing()` dựa vào để biết kế toán THẬT SỰ hiểu chế
                // độ chạy thử / thật sự đã quét mã thừa.
                'dry_run' => (bool) ($request->data()['dry_run'] ?? false),
                'deactivate_missing' => $honoursDeactivateMissing && (bool) ($request->data()['deactivate_missing'] ?? false),
                'created' => [],
                'updated' => [],
                'unchanged' => [],
                'overwritten' => [],
                'restored' => [],
                'deactivated' => [],
                'errors' => [],
            ], $result),
        ], $status);
    }]);
}

function itemSyncStaff(string $suffix = 'admin'): User
{
    return User::query()->create([
        'name' => 'Nhan su '.$suffix,
        'username' => 'item-sync-'.$suffix,
        'email' => 'item-sync-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
    ]);
}

/** Dựng đủ 4 danh mục phụ thuộc rồi trả về sản phẩm. */
function itemSyncProduct(string $code, array $overrides = []): Product
{
    $category = ProductCategory::query()->firstOrCreate(
        ['code' => $overrides['category_code'] ?? 'ALBUM'],
        ['name' => $overrides['category_name'] ?? 'ALBUM', 'is_active' => true],
    );
    $faceType = FaceType::query()->firstOrCreate(['code' => '4K'], ['name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->firstOrCreate(['code' => 'HK'], ['name' => 'Hop kim', 'is_active' => true]);
    $frameType = FrameType::query()->firstOrCreate(['code' => 'VN'], ['name' => 'Vien nhua', 'is_active' => true]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => $code,
        'name' => $overrides['name'] ?? ('San pham '.$code),
        'width_cm' => 60,
        'height_cm' => 90,
        'price' => $overrides['price'] ?? 450000,
        'quantity' => 4,
        'display_sizes' => [['width_cm' => 60, 'height_cm' => 90, 'quantity' => 4]],
        'extra_image_price' => 0,
        'is_active' => $overrides['is_active'] ?? true,
    ]);
}

/** Payload hợp lệ cho `store`/`update` (FormRequest bắt buộc 4 FK + 6 ô số). */
function itemSyncFormPayload(Product $sample, array $overrides = []): array
{
    return array_merge([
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
    ], $overrides);
}

/**
 * Toàn bộ dòng `products` của MỌI lượt gọi đã bắn ra, gộp lại.
 *
 * @return array<int, array<string, mixed>>
 */
function itemSyncRowsSent(): array
{
    $rows = [];

    foreach (Http::recorded() as [$request]) {
        $rows = array_merge($rows, $request->data()['products'] ?? []);
    }

    return $rows;
}

/*
|--------------------------------------------------------------------------
| HỢP ĐỒNG DÂY — payload phải đúng từng chữ
|--------------------------------------------------------------------------
*/

it('payload mang ĐÚNG 7 khoá của hợp đồng dây, không hơn', function () {
    $product = itemSyncProduct('AP60904KMVB', ['name' => '60x90 4KM Vien Bac', 'price' => 450000]);

    app(ProductPushService::class)->push($product);

    Http::assertSent(function ($request) use ($product) {
        $row = $request->data()['products'][0];

        expect(array_keys($row))->toBe([
            'code', 'external_id', 'name', 'price', 'is_active', 'category_code', 'category_name',
        ])
            ->and($row['code'])->toBe('AP60904KMVB')
            ->and($row['external_id'])->toBe($product->id)
            ->and($row['name'])->toBe('60x90 4KM Vien Bac')
            ->and($row['price'])->toBe(450000)
            ->and($row['is_active'])->toBeTrue()
            ->and($row['category_code'])->toBe('ALBUM')
            ->and($row['category_name'])->toBe('ALBUM')
            // Ba cờ gửi TƯỜNG MINH kể cả khi false — bên kế toán đọc `false` rõ hơn là đọc
            // "không thấy khoá nào" rồi tự đoán.
            ->and($request->data()['overwrite'])->toBeTrue()
            ->and($request->data()['dry_run'])->toBeFalse()
            ->and($request->data()['deactivate_missing'])->toBeFalse()
            ->and($request->header('X-WORKSHOP-TOKEN'))->toBe(['secret-hai-chieu']);

        return true;
    });
});

it('KHÔNG gửi 18 ô kế toán tự khai — nhất là `uom`', function () {
    // Cơ chế KÉO VỀ hiện tại ghi cứng `uom = 'Chiếc'` cho mọi dòng và để `uom` trong danh
    // sách cột được update ⇒ xoá sạch 38 dòng đơn vị tính "Bộ" kế toán tự khai. Chiều ĐẨY
    // này không được mang theo một ô nào trong nhóm đó.
    itemSyncProduct('AP60904KMVB');

    app(ProductPushService::class)->push(Product::query()->first());

    Http::assertSent(function ($request) {
        $forbidden = [
            'uom', 'uom_1', 'factor_1', 'uom_2', 'factor_2', 'min_stock', 'max_stock',
            'cost_price', 'item_type', 'default_debit_account_code', 'cogs_account_code',
            'revenue_account_code', 'sales_return_account_code', 'discount_debit_account_code',
            'discount_credit_account_code', 'default_warehouse_code', 'product_code', 'barcode',
        ];

        expect(array_intersect($forbidden, array_keys($request->data()['products'][0])))->toBe([]);

        return true;
    });
});

it('gọi đúng /api/item-sync suy ra từ endpoint đơn hàng', function () {
    itemSyncProduct('AP60904KMVB');

    app(ProductPushService::class)->push(Product::query()->first());

    Http::assertSent(fn ($request) => $request->url() === 'https://ketoan.test/api/item-sync');
});

/*
|--------------------------------------------------------------------------
| CHỈ SẢN PHẨM ĐANG BÁN
|--------------------------------------------------------------------------
*/

it('sản phẩm đã tắt KHÔNG lọt vào payload của pushMany', function () {
    itemSyncProduct('DANG-BAN');
    itemSyncProduct('DA-TAT', ['is_active' => false]);

    app(ProductPushService::class)->pushMany(Product::query()->get());

    expect(array_column(itemSyncRowsSent(), 'code'))->toBe(['DANG-BAN']);
});

it('pushableQuery bỏ hàng đã tắt — cùng tập cho lệnh, lịch và nút bấm', function () {
    itemSyncProduct('DANG-BAN');
    itemSyncProduct('DA-TAT', ['is_active' => false]);

    expect(app(ProductPushService::class)->pushableQuery()->pluck('code')->all())->toBe(['DANG-BAN']);
});

/*
|--------------------------------------------------------------------------
| CHỐT `deactivate_missing` — cờ nguy hiểm nhất của tính năng
|--------------------------------------------------------------------------
*/

it('HẠ cờ deactivate_missing khi lô gửi đi KHÔNG phải cả danh mục', function () {
    // Gửi 1/3 mã đang bán kèm cờ tắt-mã-thừa là ra lệnh cho kế toán tắt 2 mã còn lại. Chốt
    // nằm trong service để một call-site viết sau này không có cách nào bật nhầm.
    itemSyncProduct('MA-1');
    itemSyncProduct('MA-2');
    itemSyncProduct('MA-3');

    app(ProductPushService::class)->pushMany(
        Product::query()->where('code', 'MA-1')->get(),
        overwrite: true,
        deactivateMissing: true,
    );

    Http::assertSent(function ($request) {
        expect($request->data()['deactivate_missing'])->toBeFalse()
            ->and(array_column($request->data()['products'], 'code'))->toBe(['MA-1']);

        return true;
    });
});

it('HẠ cờ khi một sản phẩm đang bán bị loại vì mã hỏng — nếu không nó bị tắt oan', function () {
    // Mã rỗng bị `isPushable()` loại khỏi payload. Nếu vẫn gửi kèm cờ thì dưới mắt kế toán
    // nó thành "mã thừa" và bị tắt, dù bên in ảnh vẫn đang bán.
    itemSyncProduct('MA-TOT');
    $hong = itemSyncProduct('MA-HONG');
    $hong->forceFill(['code' => '   '])->saveQuietly();

    app(ProductPushService::class)->pushMany(
        Product::query()->get(),
        overwrite: true,
        deactivateMissing: true,
    );

    Http::assertSent(function ($request) {
        expect($request->data()['deactivate_missing'])->toBeFalse()
            ->and(array_column($request->data()['products'], 'code'))->toBe(['MA-TOT']);

        return true;
    });
});

it('sweepMissing gửi TRỌN danh mục kèm deactivate_missing = true', function () {
    itemSyncProduct('MA-1');
    itemSyncProduct('MA-2');
    itemSyncProduct('DA-TAT', ['is_active' => false]);

    app(ProductPushService::class)->sweepMissing();

    Http::assertSent(function ($request) {
        expect($request->data()['deactivate_missing'])->toBeTrue()
            // `overwrite` PHẢI là true ở lượt quét: `items.is_active` là boolean NOT NULL nên
            // một bản kế toán gác thao tác ghi `is_active` sau câu hỏi "có được đè không" sẽ
            // nhận cờ tắt-mã-thừa rồi không tắt gì cả, im lặng hoàn toàn.
            ->and($request->data()['overwrite'])->toBeTrue()
            ->and(array_column($request->data()['products'], 'code'))->toBe(['MA-1', 'MA-2']);

        return true;
    });
});

/*
|--------------------------------------------------------------------------
| 6 HOOK GHI
|--------------------------------------------------------------------------
*/

it('store() đẩy sản phẩm vừa tạo', function () {
    $sample = itemSyncProduct('SAN-CO');
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync();

    $this->postJson('/api/v1/admin/products', itemSyncFormPayload($sample))->assertOk();

    Http::assertSent(function ($request) {
        expect(array_column($request->data()['products'], 'code'))->toBe(['AP60904KMVB'])
            ->and($request->data()['products'][0]['is_active'])->toBeTrue();

        return true;
    });
});

it('update() đẩy giá mới', function () {
    $product = itemSyncProduct('AP60904KMVB', ['price' => 420000]);
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync();

    $this->putJson(
        '/api/v1/admin/products/'.$product->id,
        itemSyncFormPayload($product, ['price' => 450000]),
    )->assertOk();

    Http::assertSent(function ($request) {
        expect($request->data()['products'][0]['price'])->toBe(450000);

        return true;
    });
});

it('update() bỏ tick "đang bán" thì đẩy is_active = false ngay, không chờ lượt quét', function () {
    $product = itemSyncProduct('AP60904KMVB');
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync();

    $this->putJson(
        '/api/v1/admin/products/'.$product->id,
        itemSyncFormPayload($product, ['is_active' => false]),
    )->assertOk();

    Http::assertSent(function ($request) {
        expect($request->data()['products'][0]['is_active'])->toBeFalse()
            // Tắt được `is_active` thì BẮT BUỘC `overwrite = true`: bên kế toán cột này là
            // boolean NOT NULL nên không có "ô trống" nào để điền.
            ->and($request->data()['overwrite'])->toBeTrue()
            ->and($request->data()['deactivate_missing'])->toBeFalse();

        return true;
    });
});

it('destroy() gửi is_active = false chứ KHÔNG gửi lệnh xoá mặt hàng', function () {
    // 42/144 mã thừa đang nằm trên chứng từ thật (`AP60904K-VB` có 247 dòng, dòng gần nhất
    // là hôm nay). Xoá mặt hàng bên kế toán là chứng từ cũ mất mã hàng.
    $product = itemSyncProduct('AP60904KMVB');
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync();

    $this->deleteJson('/api/v1/admin/products/'.$product->id)->assertOk();

    Http::assertSent(function ($request) {
        $body = $request->data();

        expect($body['products'][0]['code'])->toBe('AP60904KMVB')
            ->and($body['products'][0]['is_active'])->toBeFalse()
            ->and($body['overwrite'])->toBeTrue()
            // Không một khoá nào ra lệnh xoá, và cũng không rà cả danh mục.
            ->and($body['deactivate_missing'])->toBeFalse()
            ->and(array_keys($body))->toBe(['products', 'overwrite', 'dry_run', 'deactivate_missing']);

        return true;
    });

    $this->assertDatabaseMissing('products', ['code' => 'AP60904KMVB']);
});

it('toggleActive() tách hai chiều trong CÙNG một lượt bấm', function () {
    $bat = itemSyncProduct('SE-BAT', ['is_active' => false]);
    $tat = itemSyncProduct('SE-TAT');
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync();

    $this->postJson('/api/v1/admin/products/toggle-active', ['ids' => [$bat->id, $tat->id]])->assertOk();

    $rows = collect(itemSyncRowsSent())->keyBy('code');

    expect($rows)->toHaveCount(2)
        ->and($rows['SE-BAT']['is_active'])->toBeTrue()
        ->and($rows['SE-TAT']['is_active'])->toBeFalse();
});

it('import() đẩy sản phẩm vừa upsert từ Excel', function () {
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync();

    $this->post('/api/v1/admin/products/import', ['file' => itemSyncWorkbook()])
        ->assertOk()
        ->assertJsonPath('status', true);

    expect(array_column(itemSyncRowsSent(), 'code'))->toBe(['GOA4_VN_4K_10']);
});

it('duplicate() đẩy bản nhân đôi, không đẩy bản gốc hai lần', function () {
    $product = itemSyncProduct('AP60904KMVB');
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync();

    $this->postJson('/api/v1/admin/products/duplicate', ['ids' => [$product->id]])->assertOk();

    expect(array_column(itemSyncRowsSent(), 'code'))->toBe(['AP60904KMVB-COPY']);
});

/*
|--------------------------------------------------------------------------
| KHÔNG ĐƯỢC CHẶN VIỆC LƯU
|--------------------------------------------------------------------------
*/

it('kế toán sập (HTTP 500) thì admin VẪN lưu được sản phẩm', function () {
    $sample = itemSyncProduct('SAN-CO');
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync(status: 500);

    $this->postJson('/api/v1/admin/products', itemSyncFormPayload($sample))
        ->assertOk()
        ->assertJsonPath('status', true);

    // Đã THẬT SỰ đi qua đường gọi kế toán rồi mới nuốt lỗi — không phải nhánh "cờ tắt nên
    // chẳng làm gì", nhánh đó thì test này không canh được cái gì cả.
    Http::assertSentCount(1);
    $this->assertDatabaseHas('products', ['code' => 'AP60904KMVB']);
});

it('kế toán sập giữa lượt import thì lượt nhập Excel VẪN được commit', function () {
    // `import()` gọi hook TRONG khối try của nó: một exception lọt ra là `DB::rollBack()`
    // chạy trên transaction đã commit và admin đọc "Import thất bại" cho một lượt đã thành.
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync(status: 500);

    $this->post('/api/v1/admin/products/import', ['file' => itemSyncWorkbook()])
        ->assertOk()
        ->assertJsonPath('status', true);

    Http::assertSentCount(1);
    $this->assertDatabaseHas('products', ['code' => 'GOA4_VN_4K_10']);
});

it('cờ ACCOUNTANT_SYNC_ENABLED tắt thì hook im lặng, không gọi đi đâu', function () {
    config(['services.accountant_sync.enabled' => false]);
    $sample = itemSyncProduct('SAN-CO');
    Sanctum::actingAs(itemSyncStaff());
    fakeItemSync();

    $this->postJson('/api/v1/admin/products', itemSyncFormPayload($sample))->assertOk();

    Http::assertNothingSent();
});

/** Tệp Excel nhập hàng tối thiểu — đúng 3 sheet mà `ImportProductWorkbookService` đòi. */
/*
|--------------------------------------------------------------------------
| TRẦN SỐ DÒNG MỖI LƯỢT — thứ đã giết lượt quét mã thừa ngay từ lúc viết ra
|--------------------------------------------------------------------------
|
| `deactivate_missing` chỉ có nghĩa khi payload phủ TRỌN danh mục, nên `sweepMissing()`
| KHÔNG chia lô được. Hai bên khai `max:500` trong khi có 2.177 sản phẩm đang bán ⇒ mọi
| lượt quét ăn 422 ⇒ 144 mã chết bên kế toán không bao giờ bị tắt, mà `deactivated: []`
| đọc lên y hệt một danh mục sạch.
*/

it('sweepMissing KHÔNG gửi gì khi cả danh mục vượt trần dòng của kế toán', function () {
    config(['services.accountant_sync.item_max_rows' => 2]);

    itemSyncProduct('MA-1');
    itemSyncProduct('MA-2');
    itemSyncProduct('MA-3');

    $result = app(ProductPushService::class)->sweepMissing();

    // Bắn 3 dòng qua cửa 2 dòng là 422 cho CẢ lô — nói ra bằng con số thật, đừng dán lại
    // body 422 của kế toán rồi để người vận hành tự đoán.
    expect($result['status'])->toBeFalse()
        ->and($result['message'])->toContain('3 sản phẩm đang bán')
        ->and($result['message'])->toContain('2 dòng mỗi lượt');

    Http::assertNothingSent();
});

it('send() từ chối lô vượt trần thay vì bắn đi để ăn 422', function () {
    config(['services.accountant_sync.item_max_rows' => 2]);

    itemSyncProduct('MA-1');
    itemSyncProduct('MA-2');
    itemSyncProduct('MA-3');

    $result = app(ProductPushService::class)->pushMany(Product::query()->get(), overwrite: true);

    expect($result['status'])->toBeFalse()
        ->and($result['message'])->toContain('vượt trần');

    Http::assertNothingSent();
});

/*
|--------------------------------------------------------------------------
| "ĐÃ QUÉT" PHẢI LÀ SỰ THẬT — báo cáo sai tệ hơn báo cáo rỗng
|--------------------------------------------------------------------------
*/

it('sweepMissing báo THẤT BẠI khi cờ bị hạ vì một mã hỏng — không được nhận là đã quét', function () {
    // Mã rỗng bị `isPushable()` loại ⇒ payload thiếu 1 dòng ⇒ chốt đếm hạ cờ. Lượt gọi vẫn
    // HTTP 200, `deactivated` rỗng — và trước bản vá thì chỗ gọi đọc thành "danh mục sạch".
    itemSyncProduct('MA-TOT');
    $hong = itemSyncProduct('MA-HONG');
    $hong->forceFill(['code' => '   '])->saveQuietly();

    $result = app(ProductPushService::class)->sweepMissing();

    expect($result['status'])->toBeFalse()
        ->and($result['message'])->toContain('deactivate_missing');

    Http::assertSent(fn ($request) => $request->data()['deactivate_missing'] === false);
});

it('sweepMissing báo THẤT BẠI khi kế toán NUỐT cờ deactivate_missing (bẫy #20)', function () {
    // Bản kế toán chưa khai cờ trong `rules()`: `validated()` loại nó, service ngã về mặc
    // định "không tắt gì", nhưng vẫn trả HTTP 200 và message xuôi tai.
    fakeItemSync(honoursDeactivateMissing: false);

    itemSyncProduct('MA-1');

    $result = app(ProductPushService::class)->sweepMissing();

    expect($result['status'])->toBeFalse()
        ->and($result['message'])->toContain('chưa khai cờ này');
});

it('sweepMissing KHÔNG coi danh mục rỗng là bằng chứng cả danh mục ngừng bán', function () {
    itemSyncProduct('DA-TAT', ['is_active' => false]);

    $result = app(ProductPushService::class)->sweepMissing();

    expect($result['status'])->toBeFalse();

    Http::assertNothingSent();
});

/*
|--------------------------------------------------------------------------
| ĐỘ DÀI MÃ — luật hợp lệ của form phải BẰNG trần của hợp đồng dây
|--------------------------------------------------------------------------
|
| Một mã dài không chỉ là "một dòng không sang được": nó làm payload thiếu đúng một dòng,
| chốt `coversWholeCatalog()` sai, cờ tắt-mã-thừa bị hạ VĨNH VIỄN cho cả nút, cả lệnh và
| cả lịch. Không ai nối được "admin gõ mã dài" với "mã chết không bị tắt".
*/

it('form Sản phẩm TỪ CHỐI mã dài hơn trần đồng bộ', function () {
    Sanctum::actingAs(itemSyncStaff());
    $sample = itemSyncProduct('MAU');

    $quaDai = str_repeat('A', ProductPushService::MAX_CODE_LENGTH + 1);

    $this->postJson('/api/v1/admin/products', itemSyncFormPayload($sample, ['code' => $quaDai]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('code');

    expect(Product::query()->where('code', $quaDai)->exists())->toBeFalse();
});

it('mã dài ĐÚNG bằng trần thì vẫn lưu được VÀ vẫn đi qua dây', function () {
    // Chốt nửa còn lại: siết luật hợp lệ chặt HƠN trần cũng là hỏng — mã hợp lệ mà
    // `isPushable()` loại thì vẫn hạ cờ như thường.
    Sanctum::actingAs(itemSyncStaff());
    $sample = itemSyncProduct('MAU');

    $vuaDu = str_repeat('A', ProductPushService::MAX_CODE_LENGTH);

    $this->postJson('/api/v1/admin/products', itemSyncFormPayload($sample, ['code' => $vuaDu]))
        ->assertOk()
        ->assertJsonPath('status', true);

    expect(array_column(itemSyncRowsSent(), 'code'))->toContain($vuaDu);
});

it('nhập Excel TỪ CHỐI mã dài hơn trần — cửa hậu duy nhất còn lại', function () {
    // `normalizeCode()` chỉ `strtoupper` + `trim`, không cắt độ dài, nên đường Excel là chỗ
    // duy nhất còn gieo được mã 60 ký tự vào danh mục sau khi form đã siết.
    Sanctum::actingAs(itemSyncStaff());

    $quaDai = str_repeat('B', ProductPushService::MAX_CODE_LENGTH + 1);

    $response = $this->post('/api/v1/admin/products/import', ['file' => itemSyncWorkbook($quaDai)])
        ->assertOk()
        ->assertJsonPath('status', false);

    expect(implode(' ', $response->json('result.errors') ?? []))->toContain('vượt trần')
        ->and(Product::query()->where('code', $quaDai)->exists())->toBeFalse();

    Http::assertNothingSent();
});

/*
|--------------------------------------------------------------------------
| ĐƯỜNG HOOK — có thể nặng hơn cả nút bấm, mà là đường duy nhất không có lưới
|--------------------------------------------------------------------------
*/

it('hook HẠ trần chờ mỗi lô xuống dưới mức mặc định', function () {
    // `withTimeout()` không để lại dấu trên request đã gửi, nên nếu không đọc ra được thì
    // "hook quên hạ trần" là thứ không bài nào bắt được. Bind sẵn một bản để đọc lại.
    Sanctum::actingAs(itemSyncStaff());
    $sample = itemSyncProduct('MAU');

    $service = app(ProductPushService::class);
    app()->instance(ProductPushService::class, $service);

    $this->postJson('/api/v1/admin/products', itemSyncFormPayload($sample, ['code' => 'MA-MOI']))
        ->assertOk();

    expect($service->timeoutSeconds())->toBeLessThan(30);
});

it('hook hết ngân sách thì DỪNG gửi và VẪN lưu, thay vì để PHP-FPM giết ngang', function () {
    // Ngân sách âm ⇒ hết giờ ngay từ lô đầu. Việc lưu bên in ảnh KHÔNG được ảnh hưởng, và
    // phần chưa gửi phải để lại vết — bị FPM giết thì không có exception nào để mà bắt.
    config(['services.accountant_sync.item_hook_budget_seconds' => -1]);

    Sanctum::actingAs(itemSyncStaff());
    $sample = itemSyncProduct('MAU');

    $logged = [];
    Log::listen(function ($message) use (&$logged) {
        $logged[] = $message;
    });

    $this->postJson('/api/v1/admin/products', itemSyncFormPayload($sample, ['code' => 'MA-MOI']))
        ->assertOk()
        ->assertJsonPath('status', true);

    expect(Product::query()->where('code', 'MA-MOI')->exists())->toBeTrue();

    Http::assertNothingSent();

    $canhBao = collect($logged)->first(fn ($message) => str_contains($message->message, 'hết ngân sách thời gian'));

    expect($canhBao)->not->toBeNull()
        ->and($canhBao->context['skipped_codes'])->toBe(['MA-MOI']);
});

function itemSyncWorkbook(?string $code = null): UploadedFile
{
    $code ??= 'GOA4_VN_4K_10';

    $tempPath = tempnam(sys_get_temp_dir(), 'item-sync-workbook-');
    $xlsxPath = $tempPath.'.xlsx';
    @unlink($tempPath);

    app(SimpleXlsxWorkbook::class)->write([
        [
            'name' => 'products',
            'rows' => [
                ['code', 'name', 'category_code', 'width_cm', 'height_cm', 'face_type_code', 'frame_group_code', 'frame_type_code', 'price', 'quantity', 'display_sizes', 'extra_image_price', 'color_name', 'size_summary', 'orientation', 'description', 'is_active'],
                [$code, 'Anh A4 go 10 anh', 'GOA4', 20, 30, '4K', 'HK', 'VN', 250000, 10, '10@20x30', 15000, 'AL1A', null, null, null, 1],
            ],
        ],
        [
            'name' => 'product_categories',
            'rows' => [['code', 'name'], ['GOA4', 'Anh A4 khung go']],
        ],
        [
            'name' => 'lookup',
            'rows' => [
                ['face_type_code', 'face_type_name', null, 'frame_group_code', 'frame_group_name', null, 'frame_type_code', 'frame_type_name'],
                ['4K', '4K', null, 'HK', 'Hop kim', null, 'VN', 'Vien nhua'],
            ],
        ],
    ], $xlsxPath);

    return new UploadedFile(
        $xlsxPath,
        'products.xlsx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        null,
        true,
    );
}
