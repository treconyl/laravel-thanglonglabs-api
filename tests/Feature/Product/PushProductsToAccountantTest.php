<?php

/**
 * `product:push-accountant` — lệnh đẩy danh mục vật tư, và là lệnh chạy theo lịch mỗi giờ.
 *
 * Lệnh này gửi `overwrite = true` VÀ (mặc định) quét TẮT mọi mã kế toán đang có mà bên in ảnh
 * không còn bán. Chạy thật là sửa sổ kế toán, không có nút hoàn tác. Nên chế độ mặc định là
 * CHẠY THỬ, và chạy thử ở đây là HỎI KẾ TOÁN (`dry_run = true`) chứ không phải in lại dữ liệu
 * phía gửi — người vận hành phải nhìn thấy cái SẮP BỊ ĐÈ và cái SẮP BỊ TẮT trước khi gõ
 * `--apply`.
 */

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Config::set('services.accountant_sync.endpoint', 'http://ke-toan.test/api/order-sync');
    Config::set('services.accountant_sync.item_endpoint', null);
    Config::set('services.accountant_sync.token', 'test-token');
    fakeCommandItemSync();
});

/**
 * Kế toán ĐÃ VÁ: nhận `dry_run` thì xác nhận lại bằng `result.dry_run`.
 *
 * Bản kế toán CHƯA vá không có khoá đó — FormRequest dùng `validated()` nên khoá lạ bị loại
 * trong im lặng rồi nó GHI THẬT mà vẫn trả HTTP 200 (bẫy #20, đã dính thật 05/09/2026 với
 * `/api/partner-sync`). `fakeCommandItemSync(honoursDryRun: false)` dựng lại đúng cái bẫy đó.
 *
 * 🚨 `Http::fake()` CỘNG DỒN stub và lượt khớp ĐẦU TIÊN thắng — gọi lại trong thân test KHÔNG
 * đè được stub của `beforeEach`. Thay hẳn factory rồi bật lại chốt chặn request lạ.
 */
function fakeCommandItemSync(bool $honoursDryRun = true, array $result = [], bool $ok = true, bool $honoursDeactivateMissing = true): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();

    Http::fake([
        'http://ke-toan.test/api/item-sync' => function ($request) use ($honoursDryRun, $result, $ok, $honoursDeactivateMissing) {
            $dryRun = (bool) ($request->data()['dry_run'] ?? false);
            $deactivateMissing = (bool) ($request->data()['deactivate_missing'] ?? false);

            return Http::response([
                'status' => $ok,
                'message' => $ok ? 'ok' : 'kế toán toang',
                'result' => array_merge([
                    'created' => [],
                    'updated' => [],
                    'unchanged' => [],
                    'overwritten' => [],
                    'restored' => [],
                    'deactivated' => [],
                    'errors' => [],
                ],
                    $honoursDryRun ? ['dry_run' => $dryRun] : [],
                    // Kế toán phản chiếu `deactivate_missing` bằng GIÁ TRỊ ĐÃ DÙNG — hợp
                    // đồng mà `confirmedDeactivateMissing()` dựa vào để biết lượt quét mã
                    // thừa có THẬT SỰ chạy không. `honoursDeactivateMissing: false` dựng lại
                    // bản kế toán chưa khai cờ này trong `rules()` (bẫy #20).
                    $honoursDeactivateMissing ? ['deactivate_missing' => $deactivateMissing] : [],
                    $result),
            ], 200);
        },
    ]);
}

function pushCmdProduct(string $code, bool $isActive = true): Product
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

/** Số lượt gọi có mang `deactivate_missing = true` — tức số lượt QUÉT MÃ THỪA thật sự. */
function pushCmdSweepCount(): int
{
    $count = 0;

    foreach (Http::recorded() as [$request]) {
        if (($request->data()['deactivate_missing'] ?? false) === true) {
            $count++;
        }
    }

    return $count;
}

it('mặc định là CHẠY THỬ — mọi lượt gọi mang dry_run = true', function () {
    pushCmdProduct('AP60904KMVB');

    $this->artisan('product:push-accountant')->assertSuccessful();

    Http::assertSent(function ($request) {
        // `overwrite` vẫn true vì bảng xem trước phải trả lời đúng câu "nếu gõ --apply thì
        // đè lên cái gì" — hỏi bằng overwrite=false là xem trước một lượt chạy khác với lượt
        // sắp chạy. Riêng lượt QUÉT thì overwrite=false, xem `sweepMissing()`.
        expect($request->data()['dry_run'])->toBeTrue();

        return true;
    });
});

it('chạy thử vẫn HỎI trước về mã sẽ bị tắt — có đúng MỘT lượt quét', function () {
    pushCmdProduct('MA-1');
    pushCmdProduct('MA-2');

    $this->artisan('product:push-accountant')->assertSuccessful();

    expect(pushCmdSweepCount())->toBe(1);
});

it('lượt quét hỏng KHÔNG nuốt mất bảng xem trước — bảng GHI ĐÈ vẫn phải in ra', function () {
    // 🚨 Đây là cái làm quy trình an toàn thành bất khả thi. Trần dòng hai bên lệch nhau ⇒
    // lượt quét hỏng 100% số lần ⇒ bản đầu `return FAILURE` ngay tại đó, tức TRƯỚC bảng "SẼ
    // GHI ĐÈ" — mà `config/services.php` lại bắt đọc HẾT bảng đó rồi mới được bật lịch.
    // Vòng lặp lô đã chạy xong và đã xác nhận dry_run từng lô, nên bảng ghi đè là ĐẦY ĐỦ.
    Config::set('services.accountant_sync.item_max_rows', 2);
    fakeCommandItemSync(result: [
        'overwritten' => [
            ['code' => 'MA-1', 'changes' => ['sale_price' => ['from' => 420000, 'to' => 450000]]],
        ],
    ]);

    pushCmdProduct('MA-1');
    pushCmdProduct('MA-2');
    pushCmdProduct('MA-3');

    $exit = Artisan::call('product:push-accountant');
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('SẼ GHI ĐÈ')
        ->and($output)->toContain('MA-1')
        ->and($output)->toContain('KHÔNG xem trước được phần MÃ THỪA')
        // Nói ra cả đường đi tiếp, đừng để người vận hành đoán.
        ->and($output)->toContain('--no-deactivate');

    // Lượt quét KHÔNG được bắn đi: 3 dòng qua cửa 2 dòng là 422 cho cả lô.
    expect(pushCmdSweepCount())->toBe(0);
});

it('kế toán NUỐT cờ tắt-mã-thừa thì lệnh KHÔNG kết luận "đã quét"', function () {
    // Cờ bị `validated()` loại bên kế toán (bẫy #20): HTTP 200, `deactivated` rỗng, message
    // xuôi tai. Trước bản vá thì `--apply` in "TẮT 0" rồi trả SUCCESS, còn chạy thử in
    // "kế toán ĐÃ XÁC NHẬN không ghi gì" — cả hai đều là lời khẳng định sai.
    fakeCommandItemSync(honoursDeactivateMissing: false);
    pushCmdProduct('MA-1');

    $exit = Artisan::call('product:push-accountant --apply');
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('Lượt quét mã thừa lỗi')
        ->and($output)->toContain('TẮT 0');
});

it('chạy thử với cờ bị NUỐT thì KHÔNG in câu "kế toán ĐÃ XÁC NHẬN không ghi gì"', function () {
    fakeCommandItemSync(honoursDeactivateMissing: false);
    pushCmdProduct('MA-1');

    $exit = Artisan::call('product:push-accountant');
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->not->toContain('kế toán ĐÃ XÁC NHẬN không ghi gì')
        ->and($output)->toContain('KHÔNG xem trước được phần MÃ THỪA');
});

it('--chunk lớn hơn trần của kế toán thì bị HẠ xuống, không biến mọi lô thành 422', function () {
    Config::set('services.accountant_sync.item_max_rows', 2);
    fakeCommandItemSync();

    pushCmdProduct('MA-1');
    pushCmdProduct('MA-2');
    pushCmdProduct('MA-3');

    Artisan::call('product:push-accountant --apply --chunk=1000 --no-deactivate');

    foreach (Http::recorded() as [$request]) {
        expect(count($request->data()['products']))->toBeLessThanOrEqual(2);
    }

    // Và ba mã VẪN sang đủ — hạ lô là để gửi được, không phải để bỏ bớt.
    $codes = [];
    foreach (Http::recorded() as [$request]) {
        $codes = array_merge($codes, array_column($request->data()['products'], 'code'));
    }
    expect(array_unique($codes))->toEqualCanonicalizing(['MA-1', 'MA-2', 'MA-3']);
});

it('kế toán KHÔNG xác nhận dry_run thì DỪNG và báo động', function () {
    // Nghĩa là bản kế toán đang chạy chưa hiểu cờ và RẤT CÓ THỂ vừa ghi thật. Im lặng chạy
    // tiếp là biến lệnh xem trước thành lệnh ghi đè hàng nghìn dòng.
    pushCmdProduct('AP60904KMVB');
    fakeCommandItemSync(honoursDryRun: false);

    $exit = Artisan::call('product:push-accountant');
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('KẾ TOÁN KHÔNG XÁC NHẬN dry_run');

    // Chỉ đúng lô THĂM DÒ 1 dòng đi ra, rồi dừng — không lô nào nữa, và không có lượt quét.
    Http::assertSentCount(1);
    expect(pushCmdSweepCount())->toBe(0);
});

it('--apply gửi THẬT và quét mã thừa đúng MỘT lượt, mang trọn danh mục', function () {
    pushCmdProduct('MA-1');
    pushCmdProduct('MA-2');
    pushCmdProduct('DA-TAT', isActive: false);

    $this->artisan('product:push-accountant --apply')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->data()['dry_run'] === false);
    expect(pushCmdSweepCount())->toBe(1);

    foreach (Http::recorded() as [$request]) {
        if (($request->data()['deactivate_missing'] ?? false) !== true) {
            continue;
        }

        // Lượt quét PHẢI mang cả danh mục đang bán: kế toán so "mã thừa" với chính danh sách
        // này, thiếu một mã là mã đó bị tắt oan.
        expect(array_column($request->data()['products'], 'code'))->toBe(['MA-1', 'MA-2']);
    }
});

it('--no-deactivate thì KHÔNG lượt nào ra lệnh tắt mã', function () {
    pushCmdProduct('MA-1');

    $this->artisan('product:push-accountant --apply --no-deactivate')->assertSuccessful();

    expect(pushCmdSweepCount())->toBe(0);
    Http::assertSent(fn ($request) => $request->data()['deactivate_missing'] === false);
});

it('lô gửi hỏng thì BỎ lượt quét — không tắt hàng loạt khi đường truyền đang chập', function () {
    pushCmdProduct('MA-1');
    fakeCommandItemSync(ok: false);

    $this->artisan('product:push-accountant --apply')->assertFailed();

    expect(pushCmdSweepCount())->toBe(0);
});

it('bảng SẼ BỊ TẮT in ĐỦ dòng, không cắt ở 15 như bảng xem trước', function () {
    // 42/144 mã thừa đo được 08/09/2026 đang nằm trên chứng từ thật. Cắt bảng này là giấu đi
    // đúng phần người vận hành phải đọc trước khi gõ --apply.
    pushCmdProduct('MA-1');

    $deactivated = [];
    for ($i = 1; $i <= 20; $i++) {
        $deactivated[] = ['code' => 'MA-THUA-'.$i, 'name' => 'Hang cu '.$i, 'reason' => 'không còn bán'];
    }

    fakeCommandItemSync(result: ['deactivated' => $deactivated]);

    // `Artisan::call()` + `output()` chứ KHÔNG dùng `expectsOutputToContain()`: helper đó
    // khớp theo TỪNG lượt ghi và Mockery chỉ cho một expectation "ăn" mỗi lượt, nên hai chuỗi
    // nằm CÙNG một dòng bảng thì chuỗi thứ hai không bao giờ khớp.
    $exit = Artisan::call('product:push-accountant');
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain('SẼ BỊ TẮT 20 mã không còn bán')
        ->and($output)->toContain('MA-THUA-1')
        // Dòng thứ 20 — nếu bảng bị cắt ở PREVIEW_ROWS = 15 thì chính dòng này biến mất.
        ->and($output)->toContain('MA-THUA-20');
});

it('không có sản phẩm nào đang bán thì không gọi đi đâu cả', function () {
    pushCmdProduct('DA-TAT', isActive: false);

    $this->artisan('product:push-accountant --apply')->assertSuccessful();

    Http::assertNothingSent();
});
