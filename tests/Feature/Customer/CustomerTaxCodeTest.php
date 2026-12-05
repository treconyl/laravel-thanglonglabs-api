<?php

use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Mã số thuế của khách (studio) — in lên hoá đơn bán hàng.
 *
 * `users.tax_code` nullable và KHÔNG unique: cùng một pháp nhân có thể mở nhiều tài khoản
 * (chủ shop + nhân viên) nên MST trùng nhau là bình thường.
 *
 * Hai luật nghiệp vụ chốt 2026-08-17:
 *  - Khách TỰ đăng ký ⇒ MST bắt buộc.
 *  - Admin XÁC THỰC khách (đưa sang `active`) ⇒ phải có MST mới cho qua.
 *
 * Nhưng luật thứ hai chỉ chặn đúng BƯỚC CHUYỂN trạng thái: lúc làm tính năng này có 167 khách
 * đang `active` và chưa ai có MST, chặn theo `required_if:status,active` sẽ khoá admin không
 * lưu nổi bất kỳ khách cũ nào.
 */
function taxCodeStaff(): User
{
    return grantPermissions(User::forceCreate([
        'name' => 'Admin MST',
        'username' => 'admin-mst',
        'email' => 'admin-mst@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
    ]), 'update-customer');
}

/**
 * @param  array<string, mixed>  $overrides
 */
function taxCodeCustomer(string $suffix, array $overrides = []): User
{
    return User::forceCreate(array_merge([
        'name' => 'Studio '.$suffix,
        'username' => 'studio-'.$suffix,
        'email' => 'studio-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'shop_name' => 'Studio '.$suffix,
    ], $overrides));
}

it('lưu và trả lại mã số thuế khi admin sửa khách hàng', function () {
    $customer = taxCodeCustomer('luu', ['phone' => '0901000111']);

    Sanctum::actingAs(taxCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$customer->id}", [
        'name' => 'Studio luu',
        'shop_name' => 'Studio luu',
        'status' => User::ACTIVE,
        'email' => 'studio-luu@example.com',
        'phone' => '0901000111',
        'tax_code' => '0123456789',
    ])->assertOk()->assertJsonPath('status', true);

    expect($customer->fresh()->tax_code)->toBe('0123456789');
});

it('từ chối mã số thuế sai định dạng', function () {
    $customer = taxCodeCustomer('sai');

    Sanctum::actingAs(taxCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$customer->id}", [
        'name' => 'Studio sai',
        'shop_name' => 'Studio sai',
        'status' => User::ACTIVE,
        'email' => 'studio-sai@example.com',
        'tax_code' => '12345',
    ])->assertStatus(422)->assertJsonValidationErrors('tax_code');

    expect($customer->fresh()->tax_code)->toBeNull();
});

/**
 * Từ 01/07/2025 cá nhân & hộ kinh doanh dùng số định danh cá nhân — CCCD 12 số — thay cho MST
 * (Thông tư 86/2024/TT-BTC). Phần lớn studio ảnh cưới là hộ kinh doanh, nên ô này KHÔNG nhận
 * CCCD là họ không đăng ký nổi. Đã xảy ra thật: khách #255 gõ `1234567890` cho qua ô bắt buộc,
 * để lại mã rác trong sổ kế toán.
 *
 * Nới nhưng KHÔNG mở toang: 11 hay 13 số liền vẫn phải rớt. Cho qua mọi chuỗi số dài ≤ 20 thì
 * gõ thừa/thiếu một chữ số cũng lọt, và hoá đơn ra sai mã số thuế mà không ai biết.
 */
it('nhận đúng ba dạng mã số thuế có thật', function (string $taxCode, bool $accepted) {
    $customer = taxCodeCustomer('dang');

    Sanctum::actingAs(taxCodeStaff());

    $response = $this->putJson("/api/v1/admin/customer/{$customer->id}", [
        'name' => 'Studio dang',
        'shop_name' => 'Studio dang',
        'status' => User::ACTIVE,
        'email' => 'studio-dang@example.com',
        'tax_code' => $taxCode,
    ]);

    if ($accepted) {
        $response->assertOk();
        expect($customer->fresh()->tax_code)->toBe($taxCode);

        return;
    }

    $response->assertStatus(422)->assertJsonValidationErrors('tax_code');
    expect($customer->fresh()->tax_code)->toBeNull();
})->with([
    'MST doanh nghiệp 10 số' => ['0101234567', true],
    'CCCD 12 số' => ['001099012345', true],
    'MST đơn vị trực thuộc' => ['0101234567-001', true],
    '11 số' => ['01012345678', false],
    '13 số liền không dấu' => ['0101234567001', false],
    'có khoảng trắng' => ['0101 234567', false],
    'lẫn chữ cái' => ['MST0101234567', false],
    'dấu - đứng cuối' => ['0101234567-', false],
    'dấu - đứng đầu' => ['-0101234567', false],
]);

it('cho khách hộ kinh doanh đăng ký bằng CCCD', function () {
    $this->postJson('/api/v1/user/register', [
        'name' => 'Ho Kinh Doanh',
        'shop_name' => 'Studio Ho Kinh Doanh',
        'email' => 'ho-kinh-doanh@example.com',
        'phone' => '0902000444',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'agree' => true,
        'heard_from' => 'Facebook',
        'tax_code' => '001099012345',
    ])->assertOk();

    expect(User::where('email', 'ho-kinh-doanh@example.com')->value('tax_code'))
        ->toBe('001099012345');
});

it('KHÔNG xoá mã số thuế khi request không gửi khoá đó', function () {
    // Form cũ / màn khác không có ô MST mà vẫn lưu khách thì tuyệt đối không được ghi đè
    // trắng số admin đã nhập.
    $customer = taxCodeCustomer('giu', ['tax_code' => '0123456789-001']);

    Sanctum::actingAs(taxCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$customer->id}", [
        'name' => 'Studio giu',
        'shop_name' => 'Studio giu',
        'status' => User::ACTIVE,
        'email' => 'studio-giu@example.com',
    ])->assertOk();

    expect($customer->fresh()->tax_code)->toBe('0123456789-001');
});

it('cho khách tự đăng ký không cần mã số thuế, kiểm định dạng khi có gửi', function () {
    $payload = [
        'name' => 'Studio Moi',
        'shop_name' => 'Studio Moi',
        'email' => 'studio-moi@example.com',
        'phone' => '0902000333',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'agree' => true,
        'heard_from' => 'Facebook',
    ];

    $this->postJson('/api/v1/user/register', $payload)->assertOk();
    expect(User::where('email', 'studio-moi@example.com')->value('tax_code'))->toBeNull();
    expect(User::where('email', 'studio-moi@example.com')->value('status'))->toBe(User::PENDING);

    $payload = ['email' => 'studio-moi-2@example.com', 'phone' => '0902000444'] + $payload;

    $this->postJson('/api/v1/user/register', $payload + ['tax_code' => '12345'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('tax_code');

    $this->postJson('/api/v1/user/register', $payload + ['tax_code' => '0123456789'])
        ->assertOk();

    expect(User::where('email', 'studio-moi-2@example.com')->value('tax_code'))->toBe('0123456789');
});

it('chặn xác thực khách khi chưa có mã số thuế', function () {
    $pending = taxCodeCustomer('cho-duyet', ['status' => User::PENDING]);

    Sanctum::actingAs(taxCodeStaff());

    $base = [
        'name' => 'Studio cho-duyet',
        'shop_name' => 'Studio cho-duyet',
        'email' => 'studio-cho-duyet@example.com',
        'status' => User::ACTIVE,
    ];

    $this->putJson("/api/v1/admin/customer/{$pending->id}", $base)
        ->assertStatus(422)
        ->assertJsonValidationErrors('tax_code');

    expect($pending->fresh()->status)->toBe(User::PENDING);

    $this->putJson("/api/v1/admin/customer/{$pending->id}", $base + ['tax_code' => '0123456789'])
        ->assertOk();

    expect($pending->fresh())
        ->status->toBe(User::ACTIVE)
        ->tax_code->toBe('0123456789');
});

it('không bắt khách đang active phải điền MST mới lưu được', function () {
    $legacy = taxCodeCustomer('khach-cu');

    Sanctum::actingAs(taxCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$legacy->id}", [
        'name' => 'Khach Cu Doi Ten',
        'shop_name' => 'Studio khach-cu',
        'email' => 'studio-khach-cu@example.com',
        'status' => User::ACTIVE,
    ])->assertOk();

    expect($legacy->fresh()->name)->toBe('Khach Cu Doi Ten');
});

it('in mã số thuế lên hoá đơn, và bỏ hẳn dòng đó khi khách không có', function () {
    $owner = taxCodeCustomer('hoa-don', ['tax_code' => '0101234567']);

    $order = Order::forceCreate([
        'code' => 'MST-001',
        'user_id' => $owner->id,
        'status' => Order::STATUS_IN_PRODUCTION,
        'total_amount' => 100000,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'SP-MST',
        'product_name' => 'SP MST',
        'quantity' => 1,
        'base_price' => 100000,
        'line_total' => 100000,
        'images' => [],
    ]);

    Sanctum::actingAs($owner);

    $captured = [];
    View::composer('invoices.sales-invoice', function ($view) use (&$captured) {
        $captured = $view->getData();
    });

    $this->get("/api/v1/user/orders/{$order->id}/invoice")->assertOk();

    expect($captured['customerTaxCode'])->toBe('0101234567');
    expect(View::make('invoices.sales-invoice', $captured)->render())
        ->toContain('Mã số thuế')
        ->toContain('0101234567');

    // Khách không có MST ⇒ không in dòng đó ra hoá đơn.
    $owner->forceFill(['tax_code' => null])->save();
    $this->get("/api/v1/user/orders/{$order->id}/invoice")->assertOk();

    expect($captured['customerTaxCode'])->toBeNull();
    expect(View::make('invoices.sales-invoice', $captured)->render())->not->toContain('Mã số thuế');
});

it('gửi mã số thuế của CHỦ SHOP sang kế toán', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');
    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response(['status' => true], 200),
        // A produced order is already past the invoice milestone, so the HD signal fires too.
        '*/api/order-invoice' => Http::response(['status' => true], 200),
    ]);

    $owner = taxCodeCustomer('chu-shop-sync', ['tax_code' => '0101234567']);

    // Nhân viên đặt hộ: MST phải lấy của CHỦ SHOP, vì pháp nhân nằm ở đó.
    $staff = taxCodeCustomer('nv-sync', ['parent_user_id' => $owner->id]);

    $order = Order::forceCreate([
        'code' => 'MST-SYNC',
        'user_id' => $staff->id,
        'status' => Order::STATUS_PRODUCED,
        'total_amount' => 100000,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'SP-MST',
        'product_name' => 'SP MST',
        'quantity' => 1,
        'base_price' => 100000,
        'line_total' => 100000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) use ($owner) {
        if (! str_ends_with($request->url(), '/order-sync')) {
            return false;
        }

        $data = $request->data();

        expect($data['customer']['tax_code'])->toBe('0101234567')
            ->and($data['customer']['external_id'])->toBe($owner->id);

        return true;
    });
});
