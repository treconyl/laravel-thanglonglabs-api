<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Chiều BÁN HÀNG → KẾ TOÁN khi admin thêm/sửa hồ sơ khách.
 *
 * Trước đây chỉ có `customer:push-accountant` chạy tay và `SyncOrderToAccountantJob` (chờ tới
 * lúc đơn đầu tiên đạt `checked`). Nghĩa là thêm khách ở đây thì bên kế toán KHÔNG biết gì cho
 * tới khi khách đó đặt đơn — danh mục hai bên lệch nhau suốt quãng giữa.
 *
 * Hai thứ phải giữ:
 * - mã đẩy sang đúng quy tắc `OrderSyncService`: `customer_code` nếu có, không thì `KH-{id}`,
 *   để không đẻ ra loại mã thứ ba;
 * - kế toán sập KHÔNG được chặn admin lưu khách (trừ khi ĐỔI MÃ, xem `CustomerCodeRenameTest`).
 */
function pushOnSaveStaff(): User
{
    return grantPermissions(User::forceCreate([
        'name' => 'Admin đẩy',
        'username' => 'admin-day',
        'email' => 'admin-day@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
    ]), 'update-customer');
}

beforeEach(function () {
    config([
        'services.accountant_sync.enabled' => true,
        'services.accountant_sync.endpoint' => 'https://ketoan.test/api/order-sync',
        'services.accountant_sync.partner_endpoint' => null,
        'services.accountant_sync.token' => 'secret-hai-chieu',
        'services.accountant_sync.token_header' => 'X-WORKSHOP-TOKEN',
    ]);

    Sanctum::actingAs(pushOnSaveStaff());
});

it('thêm khách có mã thì gieo sang danh mục kế toán bằng đúng mã đó', function () {
    Http::fake(['ketoan.test/*' => Http::response(['status' => true, 'message' => 'ok', 'result' => []])]);

    $this->postJson('/api/v1/admin/customer', [
        'name' => 'STUDIO MẪU A',
        'shop_name' => 'STUDIO MẪU A',
        'email' => 'paris@example.com',
        'phone' => '0901234567',
        'customer_code' => '24042',
        'status' => User::ACTIVE,
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertOk();

    Http::assertSent(function ($request) {
        // Endpoint danh mục suy ra từ endpoint đơn: /order-sync → /partner-sync.
        return $request->url() === 'https://ketoan.test/api/partner-sync'
            && $request->header('X-WORKSHOP-TOKEN') === ['secret-hai-chieu']
            && $request['customers'][0]['code'] === '24042'
            && $request['customers'][0]['shop_name'] === 'STUDIO MẪU A';
    });
});

it('khách chưa có mã thì gieo bằng mã tự sinh KH-{id}, đúng quy tắc của đồng bộ đơn', function () {
    Http::fake(['ketoan.test/*' => Http::response(['status' => true, 'message' => 'ok', 'result' => []])]);

    $this->postJson('/api/v1/admin/customer', [
        'name' => 'KHÁCH MỚI',
        'shop_name' => 'KHÁCH MỚI',
        'email' => 'moi@example.com',
        'phone' => '0909999999',
        'status' => User::ACTIVE,
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertOk();

    $user = User::where('email', 'moi@example.com')->firstOrFail();

    Http::assertSent(fn ($request) => $request['customers'][0]['code'] === 'KH-'.$user->id);
});

it('sửa khách cũng gieo lại — gán mã thật xong là kế toán biết ngay', function () {
    $customer = User::forceCreate([
        'name' => 'Studio cũ',
        'username' => 'studio-cu',
        'email' => 'cu@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'phone' => '0901000111',
    ]);

    Http::fake(['ketoan.test/*' => Http::response(['status' => true, 'message' => 'ok', 'result' => ['code_renames' => []]])]);

    $this->putJson("/api/v1/admin/customer/{$customer->id}", [
        'name' => 'Studio cũ',
        'shop_name' => 'Studio cũ',
        'status' => User::ACTIVE,
        'email' => 'cu@example.com',
        'phone' => '0901000111',
        'customer_code' => '220019',
    ])->assertOk();

    Http::assertSent(fn ($request) => $request['customers'][0]['code'] === '220019');
});

it('kế toán sập thì vẫn lưu được khách', function () {
    Http::fake(['ketoan.test/*' => Http::response(['status' => false, 'message' => 'toang'], 500)]);

    $this->postJson('/api/v1/admin/customer', [
        'name' => 'KHÁCH B',
        'shop_name' => 'KHÁCH B',
        'email' => 'b@example.com',
        'phone' => '0908888888',
        'status' => User::ACTIVE,
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertOk()->assertJsonPath('status', true);

    expect(User::where('email', 'b@example.com')->exists())->toBeTrue();
});

it('bấm Lưu MỘT hồ sơ khách KHÔNG được xin ghi đè sổ kế toán', function () {
    // 🚨 Đây là lưới chặn của lỗi "công tắc bị đi vòng".
    // Ghi đè 4 ô bên kế toán là thao tác không hoàn tác được, và nó chỉ được phép xảy ra ở
    // hai chỗ người ta CHỦ ĐỘNG làm: nút "Đồng bộ kế toán" và `customer:push-accountant
    // --apply`. Nhân viên bán hàng sửa số điện thoại một khách rồi bấm Lưu thì không.
    //
    // Trước khi có cờ này, cả ba đường chỉ chung một công tắc `ACCOUNTANT_SYNC_ENABLED`
    // (trên prod đang TRUE) ⇒ deploy xong là mỗi cú bấm Lưu ghi đè ngay 4 ô, chưa ai sao
    // lưu, chưa ai xem trước.
    Http::fake(['ketoan.test/*' => Http::response(['status' => true, 'message' => 'ok', 'result' => []])]);

    $this->postJson('/api/v1/admin/customer', [
        'name' => 'KHÁCH D',
        'shop_name' => 'KHÁCH D',
        'email' => 'd@example.com',
        'phone' => '0906666666',
        'customer_code' => '24042',
        'status' => User::ACTIVE,
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertOk();

    Http::assertSent(function ($request) {
        expect($request->data()['overwrite'])->toBeFalse()
            ->and($request->data()['dry_run'])->toBeFalse();

        return true;
    });
});

it('sửa hồ sơ khách cũng vậy — overwrite phải là false', function () {
    $customer = User::forceCreate([
        'name' => 'Studio giữ tên',
        'username' => 'studio-giu-ten',
        'email' => 'giu-ten@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'phone' => '0901000222',
        'customer_code' => '24013',
    ]);

    Http::fake(['ketoan.test/*' => Http::response(['status' => true, 'message' => 'ok', 'result' => []])]);

    $this->putJson("/api/v1/admin/customer/{$customer->id}", [
        'name' => 'Studio giữ tên',
        'shop_name' => 'Studio giữ tên',
        'status' => User::ACTIVE,
        'email' => 'giu-ten@example.com',
        'phone' => '0901000222',
        'customer_code' => '24013',
    ])->assertOk();

    Http::assertSent(fn ($request) => $request->data()['overwrite'] === false);
});

it('không gọi đi khi cờ đồng bộ đang tắt', function () {
    config(['services.accountant_sync.enabled' => false]);
    Http::fake();

    $this->postJson('/api/v1/admin/customer', [
        'name' => 'KHÁCH C',
        'shop_name' => 'KHÁCH C',
        'email' => 'c@example.com',
        'phone' => '0907777777',
        'status' => User::ACTIVE,
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertOk();

    Http::assertNothingSent();
});
