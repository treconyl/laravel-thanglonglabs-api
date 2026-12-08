<?php

use App\Models\Address;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * `customer:push-accountant` — gieo danh mục đối tượng bên kế toán trước khi có đơn.
 *
 * Lệnh này gửi `overwrite = true`: chạy thật là GHI ĐÈ tên cửa hàng / người liên hệ / SĐT
 * / email của đối tượng trùng mã, không có nút hoàn tác. Nên chế độ mặc định là CHẠY THỬ,
 * và chạy thử ở đây là HỎI KẾ TOÁN (`dry_run = true`) chứ không phải in lại dữ liệu phía
 * gửi — người vận hành phải nhìn thấy cái SẮP BỊ ĐÈ trước khi gõ `--apply`.
 */
beforeEach(function () {
    Config::set('services.accountant_sync.endpoint', 'http://ke-toan.test/api/order-sync');
    Config::set('services.accountant_sync.partner_endpoint', null);
    Config::set('services.accountant_sync.token', 'test-token');
    fakePartnerSync();
});

/**
 * Kế toán ĐÃ VÁ: nhận `dry_run` thì xác nhận lại bằng `result.dry_run`.
 *
 * Bản kế toán CHƯA vá không có khoá đó — `PartnerSyncRequest` dùng `validated()` nên khoá
 * lạ bị loại trong im lặng rồi nó GHI THẬT mà vẫn trả HTTP 200. Đó là lý do lệnh bắt buộc
 * phải có xác nhận; `fakePartnerSync(honoursDryRun: false)` dựng lại đúng cái bẫy đó.
 */
function fakePartnerSync(bool $honoursDryRun = true, array $result = []): void
{
    // 🚨 `Http::fake()` CỘNG DỒN stub và lượt khớp ĐẦU TIÊN thắng — gọi lại trong thân test
    // KHÔNG đè được stub đã dựng ở `beforeEach`, nó chỉ nằm im phía sau. Thay hẳn factory
    // rồi bật lại chốt chặn request lạ của `Tests\TestCase::setUp()`.
    Http::swap(new Factory);
    Http::preventStrayRequests();

    Http::fake([
        'http://ke-toan.test/api/partner-sync' => function ($request) use ($honoursDryRun, $result) {
            $dryRun = (bool) ($request->data()['dry_run'] ?? false);

            return Http::response([
                'status' => true,
                'result' => array_merge([
                    'created' => ['24042'],
                    'updated' => [],
                    'unchanged' => [],
                    'errors' => [],
                ], $honoursDryRun ? ['dry_run' => $dryRun] : [], $result),
            ], 200);
        },
    ]);
}

function pushShop(string $suffix, array $overrides = []): User
{
    return User::forceCreate(array_merge([
        'name' => 'Shop '.$suffix,
        'username' => 'push-'.$suffix,
        'email' => 'push-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'shop_name' => 'Shop '.$suffix,
    ], $overrides));
}

it('chạy thử HỎI kế toán bằng dry_run — và kế toán phải xác nhận là không ghi', function () {
    pushShop('thu', ['customer_code' => '24042']);

    $this->artisan('customer:push-accountant')->assertSuccessful();

    // Mọi lượt gọi của chế độ chạy thử đều mang dry_run=true. `overwrite` vẫn true vì
    // bảng xem trước phải trả lời đúng câu "nếu gõ --apply thì đè lên cái gì" — hỏi bằng
    // overwrite=false là xem trước một lượt chạy khác với lượt sắp chạy.
    Http::assertSent(function ($request) {
        expect($request->data()['dry_run'])->toBeTrue()
            ->and($request->data()['overwrite'])->toBeTrue();

        return true;
    });
});

it('chạy thử in ra CÁI SẮP BỊ ĐÈ, lấy từ kế toán chứ không phải từ DB bán hàng', function () {
    pushShop('xem-truoc', ['customer_code' => '24042']);
    fakePartnerSync(result: [
        'created' => [],
        'updated' => ['24042'],
        'overwritten' => [
            ['code' => '24042', 'changes' => [
                'name' => ['from' => 'SHOP MẪU B _OHĐ - Tỉnh X', 'to' => 'SHOP MẪU B'],
                'phone' => ['from' => '', 'to' => '0900004117'],
            ]],
        ],
    ]);

    // `Artisan::call()` + `output()` chứ KHÔNG dùng `$this->artisan()->expectsOutputToContain()`:
    // helper đó khớp theo TỪNG lượt ghi và Mockery chỉ cho một expectation "ăn" mỗi lượt,
    // nên hai chuỗi nằm CÙNG một dòng bảng thì chuỗi thứ hai không bao giờ khớp — mà cả
    // "tên cũ" lẫn "tên mới" thì đương nhiên nằm chung một dòng.
    $exit = Artisan::call('customer:push-accountant');
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain('SẼ GHI ĐÈ 1 đối tượng, 2 ô')
        // Tên kế toán ĐANG CÓ — thứ mà bản trước của lệnh này không đọc được và tự thú
        // nhận là "không đọc được", trong khi nó chính là thứ sắp mất.
        ->and($output)->toContain('SHOP MẪU B _OHĐ - Tỉnh X')
        ->and($output)->toContain('SHOP MẪU B')
        ->and($output)->toContain('0900004117');
});

it('kế toán KHÔNG xác nhận dry_run thì DỪNG NGAY sau lô thăm dò 1 khách', function () {
    // Đây là cái bẫy có thật: bản kế toán chưa vá nuốt cờ `dry_run` rồi ghi thật mà vẫn
    // trả "ok". Lệnh phải coi im lặng là ĐÃ GHI: thăm dò đúng 1 khách rồi dừng, chứ không
    // hồn nhiên gửi nốt 200 khách còn lại.
    pushShop('be-thu-nhat', ['customer_code' => '24042']);
    pushShop('be-thu-hai', ['customer_code' => '24043']);
    pushShop('be-thu-ba', ['customer_code' => '24044']);
    fakePartnerSync(honoursDryRun: false);

    $this->artisan('customer:push-accountant', ['--chunk' => 100])
        ->expectsOutputToContain('KHÔNG XÁC NHẬN dry_run')
        ->assertFailed();

    // ĐÚNG MỘT lượt gọi, đúng MỘT khách trong đó.
    Http::assertSentCount(1);
    Http::assertSent(function ($request) {
        expect($request->data()['customers'])->toHaveCount(1);

        return true;
    });
});

it('chạy thử KHÔNG bao giờ gửi lệnh ghi — dù kế toán có xác nhận hay không', function () {
    pushShop('khong-ghi', ['customer_code' => '24042']);

    $this->artisan('customer:push-accountant')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->data()['dry_run'] === true);
});

it('suy ra endpoint partner-sync từ endpoint order-sync', function () {
    // Thiếu một dòng .env không được làm hỏng lặng — cùng quy tắc với CreateAccountantInvoiceJob.
    pushShop('suy-ra', ['customer_code' => '24042']);

    $this->artisan('customer:push-accountant', ['--apply' => true])->assertSuccessful();

    Http::assertSent(fn ($request) => $request->url() === 'http://ke-toan.test/api/partner-sync');
});

it('chỉ đẩy khách ĐÃ có mã, và bỏ tài khoản nhân viên', function () {
    $chu = pushShop('chu', ['customer_code' => '24042']);
    withoutCustomerCode(pushShop('chua-co-ma'));
    // Nhân viên dùng chung pháp nhân với chủ — đẩy sang là đẻ đối tượng thừa.
    pushShop('nhan-vien', ['customer_code' => '24999', 'parent_user_id' => $chu->id]);

    $this->artisan('customer:push-accountant', ['--apply' => true])->assertSuccessful();

    Http::assertSent(function ($request) use ($chu) {
        $codes = array_column($request->data()['customers'], 'code');

        expect($codes)->toBe(['24042'])
            ->and($request->data()['customers'][0]['external_id'])->toBe($chu->id);

        return true;
    });
});

it('gộp địa chỉ mặc định từ sổ địa chỉ', function () {
    // `users` không có cột `address`; đọc thẳng `$user->address` sẽ luôn ra null.
    $shop = pushShop('dia-chi', ['customer_code' => '24042']);

    Address::forceCreate([
        'user_id' => $shop->id,
        'name' => 'Shop dia-chi',
        'address_line' => '12 Phố Mẫu',
        'province' => 'Hà Nội',
        'is_default' => true,
    ]);

    $this->artisan('customer:push-accountant', ['--apply' => true])->assertSuccessful();

    Http::assertSent(function ($request) {
        expect($request->data()['customers'][0]['address'])->toBe('12 Phố Mẫu, Hà Nội');

        return true;
    });
});

it('gửi token ở header đã cấu hình', function () {
    Config::set('services.accountant_sync.token_header', 'X-WORKSHOP-TOKEN');
    pushShop('token', ['customer_code' => '24042']);

    $this->artisan('customer:push-accountant', ['--apply' => true])->assertSuccessful();

    Http::assertSent(fn ($request) => $request->hasHeader('X-WORKSHOP-TOKEN', 'test-token'));
});

it('dừng khi chưa cấu hình token', function () {
    Config::set('services.accountant_sync.token', '');
    pushShop('thieu-token', ['customer_code' => '24042']);

    $this->artisan('customer:push-accountant', ['--apply' => true])->assertFailed();

    Http::assertNothingSent();
});

it('báo không có gì để đẩy khi chưa khách nào có mã', function () {
    withoutCustomerCode(pushShop('chua-ai-co-ma'));

    $this->artisan('customer:push-accountant', ['--apply' => true])->assertSuccessful();

    Http::assertNothingSent();
});

it('gửi email thật và người liên hệ sang kế toán', function () {
    // `partners.representative ← users.name`, còn `partners.name ← shop_name ?: name`.
    pushShop('email-that', [
        'customer_code' => '24042',
        'name' => 'Chị Lan',
        'shop_name' => 'STUDIO MẪU A',
        'email' => 'rep-a@example.com',
    ]);

    $this->artisan('customer:push-accountant', ['--apply' => true])->assertSuccessful();

    Http::assertSent(function ($request) {
        $row = $request->data()['customers'][0];

        expect($row['email'])->toBe('rep-a@example.com')
            ->and($row['representative'])->toBe('Chị Lan')
            ->and($row['shop_name'])->toBe('STUDIO MẪU A');

        return true;
    });
});

it('KHÔNG đẩy email TỰ SINH sang danh mục kế toán', function (string $email) {
    // `users.email` là NOT NULL + UNIQUE nên tài khoản nào cũng có chuỗi trong ô đó, kể cả
    // khi hệ thống tự bịa ra để lấp cột. Kế toán hiện có 0/816 đối tượng khai email — đẩy
    // mấy địa chỉ này sang là biến danh mục sạch thành danh mục toàn hộp thư không tồn tại.
    pushShop('tu-sinh', ['customer_code' => '24042', 'email' => $email]);

    $this->artisan('customer:push-accountant', ['--apply' => true])->assertSuccessful();

    Http::assertSent(function ($request) {
        expect($request->data()['customers'][0]['email'])->toBeNull();

        return true;
    });
})->with([
    'khách vãng lai lập ở quầy' => 'walkin+0900004117@walkin.example.test',
    'do chính kế toán đẩy sang' => 'kh+203001@ketoan.example.test',
]);

it('phải có cờ --include-unassigned mới đẩy khách chưa gán mã', function () {
    // Chỉ còn là dòng cũ chưa chạy `customer:backfill-codes`.
    $chuaCoMa = withoutCustomerCode(pushShop('chua-gan-ma'));

    $this->artisan('customer:push-accountant', ['--apply' => true, '--include-unassigned' => true])
        ->assertSuccessful();

    Http::assertSent(function ($request) use ($chuaCoMa) {
        expect(array_column($request->data()['customers'], 'code'))->toBe(['KH-'.$chuaCoMa->id]);

        return true;
    });
});

it('chạy thử với --include-unassigned thì hỏi luôn về khách chưa gán mã', function () {
    $chuaCoMa = withoutCustomerCode(pushShop('thu-khong-ma'));

    $this->artisan('customer:push-accountant', ['--include-unassigned' => true])->assertSuccessful();

    Http::assertSent(function ($request) use ($chuaCoMa) {
        expect(array_column($request->data()['customers'], 'code'))->toBe(['KH-'.$chuaCoMa->id])
            ->and($request->data()['dry_run'])->toBeTrue();

        return true;
    });
});

it('--apply gửi thật: overwrite=true và dry_run=false', function () {
    // Cặp cờ này LÀ hợp đồng với bên kế toán. Gửi thiếu `overwrite` thì kế toán phải hiểu
    // là false (fail-safe), nên ở đây phải thấy nó bật tường minh.
    pushShop('gui-that', ['customer_code' => '24042']);

    $this->artisan('customer:push-accountant', ['--apply' => true])->assertSuccessful();

    Http::assertSent(function ($request) {
        expect($request->data()['overwrite'])->toBeTrue()
            ->and($request->data()['dry_run'])->toBeFalse();

        return true;
    });
});

it('--apply in bảng ghi đè theo khuôn `changes` của kế toán, đủ cả 4 ô', function () {
    pushShop('da-de', ['customer_code' => '24042']);
    fakePartnerSync(result: [
        'created' => [],
        'updated' => ['24042'],
        'overwritten' => [
            ['code' => '24042', 'changes' => [
                'name' => ['from' => 'IFAN STUDIO_OHĐ', 'to' => 'IFAN STUDIO'],
                'representative' => ['from' => 'Chị Mai', 'to' => 'Chị Lan'],
                'phone' => ['from' => '0912000111', 'to' => '0900004117'],
                'email' => ['from' => '', 'to' => 'rep-b@example.com'],
            ]],
        ],
    ]);

    $exit = Artisan::call('customer:push-accountant', ['--apply' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        // "GHI ĐÈ TÊN n đối tượng" là câu nói sai: cờ overwrite phủ 4 ô.
        ->and($output)->toContain('GHI ĐÈ 1 đối tượng, 4 ô')
        ->and($output)->toContain('IFAN STUDIO_OHĐ')
        ->and($output)->toContain('Chị Mai')
        ->and($output)->toContain('Người liên hệ')
        ->and($output)->toContain('rep-b@example.com');
});
