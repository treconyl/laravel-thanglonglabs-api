<?php

use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Mã khách hàng (`users.customer_code`) — khớp `partners.code` bên phần mềm kế toán.
 *
 * Danh mục đối tượng bên kế toán nhập từ phần mềm cũ, mã đánh theo tỉnh (`24042` Hà Nội,
 * `221018` Hưng Yên…). Trước cột này, `OrderSyncService` tự chế `KH-{users.id}` nên khách
 * đã có trong danh mục bị sinh thêm partner thứ hai → công nợ một cửa hàng nằm ở hai sổ.
 *
 * Hai luật chốt 2026-08-17:
 *  - Điền mã ⇒ chứng từ bám đúng partner sẵn có.
 *  - Bỏ trống ⇒ tài khoản chủ được tự gán `KH-{id}` (xem `User::booted()`).
 */
function customerCodeStaff(): User
{
    return grantPermissions(User::forceCreate([
        'name' => 'Admin MKH',
        'username' => 'admin-mkh',
        'email' => 'admin-mkh@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
    ]), 'update-customer');
}

/**
 * @param  array<string, mixed>  $overrides
 */
function customerCodeShop(string $suffix, array $overrides = []): User
{
    return User::forceCreate(array_merge([
        'name' => 'Shop '.$suffix,
        'username' => 'shop-'.$suffix,
        'email' => 'shop-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'shop_name' => 'Shop '.$suffix,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function customerCodePayload(string $suffix, array $overrides = []): array
{
    return array_merge([
        'name' => 'Shop '.$suffix,
        'shop_name' => 'Shop '.$suffix,
        'email' => 'shop-'.$suffix.'@example.com',
        'status' => User::ACTIVE,
    ], $overrides);
}

it('lưu và trả lại mã khách hàng khi admin sửa', function () {
    $customer = customerCodeShop('luu');

    Sanctum::actingAs(customerCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$customer->id}", customerCodePayload('luu', [
        'customer_code' => '24042',
    ]))->assertOk()->assertJsonPath('status', true);

    expect($customer->fresh()->customer_code)->toBe('24042');

    $this->getJson("/api/v1/admin/customer/{$customer->id}")
        ->assertOk()
        ->assertJsonPath('result.customer_code', '24042');
});

it('chặn hai khách dùng chung một mã', function () {
    // `partners.code` bên kế toán UNIQUE — trùng mã ở đây là dồn doanh thu hai cửa hàng
    // vào chung một đối tượng, sổ sai mà không có lỗi nào bật lên.
    customerCodeShop('da-co', ['customer_code' => '24042']);
    $other = customerCodeShop('trung');

    Sanctum::actingAs(customerCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$other->id}", customerCodePayload('trung', [
        'customer_code' => '24042',
    ]))->assertStatus(422)->assertJsonValidationErrors('customer_code');

    expect($other->fresh()->customer_code)->toBe('KH-'.$other->id);
});

it('cho phép lưu lại chính mã của mình', function () {
    $customer = customerCodeShop('giu-ma', ['customer_code' => '221018']);

    Sanctum::actingAs(customerCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$customer->id}", customerCodePayload('giu-ma', [
        'name' => 'Shop doi ten',
        'customer_code' => '221018',
    ]))->assertOk();

    expect($customer->fresh())
        ->name->toBe('Shop doi ten')
        ->customer_code->toBe('221018');
});

it('từ chối mã có khoảng trắng', function () {
    $customer = customerCodeShop('sai-dinh-dang');

    Sanctum::actingAs(customerCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$customer->id}", customerCodePayload('sai-dinh-dang', [
        'customer_code' => '24 042',
    ]))->assertStatus(422)->assertJsonValidationErrors('customer_code');

    expect($customer->fresh()->customer_code)->toBe('KH-'.$customer->id);
});

it('KHÔNG xoá mã khách hàng khi request không gửi khoá đó', function () {
    $customer = customerCodeShop('khong-gui', ['customer_code' => '228017']);

    Sanctum::actingAs(customerCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$customer->id}", customerCodePayload('khong-gui'))
        ->assertOk();

    expect($customer->fresh()->customer_code)->toBe('228017');
});

it('ô để trống trên tài khoản chủ thì GIỮ mã đang có', function () {
    $customer = customerCodeShop('rong-1', ['customer_code' => '24042']);

    Sanctum::actingAs(customerCodeStaff());

    $this->putJson("/api/v1/admin/customer/{$customer->id}", customerCodePayload('rong-1', [
        'customer_code' => '',
    ]))->assertOk();

    expect($customer->fresh()->customer_code)->toBe('24042');
});

it('ô để trống trên tài khoản con lưu thành null chứ không phải chuỗi rỗng', function () {
    // Cột đang UNIQUE: lưu `''` thì tài khoản thứ hai để trống ô này sẽ ăn lỗi trùng mã.
    $owner = customerCodeShop('chu');
    $first = customerCodeShop('rong-2', ['parent_user_id' => $owner->id]);
    $second = customerCodeShop('rong-3', ['parent_user_id' => $owner->id]);

    Sanctum::actingAs(customerCodeStaff());

    foreach ([[$first, 'rong-2'], [$second, 'rong-3']] as [$member, $suffix]) {
        $this->putJson("/api/v1/admin/customer/{$member->id}", customerCodePayload($suffix, ['customer_code' => '']))
            ->assertOk();

        expect($member->fresh()->customer_code)->toBeNull();
    }
});

it('tìm được khách hàng theo mã ở danh sách', function () {
    customerCodeShop('tim-thay', ['customer_code' => '24112']);
    customerCodeShop('khong-lien-quan', ['customer_code' => '24999']);

    Sanctum::actingAs(customerCodeStaff());

    $this->getJson('/api/v1/admin/customer?keywords=24112')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.customer_code', '24112');
});

it('gửi mã khách hàng của CHỦ SHOP sang kế toán', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');
    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response(['status' => true], 200),
        // A produced order is already past the invoice milestone, so the HD signal fires too.
        '*/api/order-invoice' => Http::response(['status' => true], 200),
    ]);

    $owner = customerCodeShop('chu-shop', ['customer_code' => '24042']);
    // Nhân viên đặt hộ: mã đối tượng nằm ở CHỦ SHOP, đơn vẫn phải vào đúng sổ của shop.
    $staff = customerCodeShop('nhan-vien', ['parent_user_id' => $owner->id]);

    $order = Order::forceCreate([
        'code' => 'MKH-SYNC',
        'user_id' => $staff->id,
        'status' => Order::STATUS_PRODUCED,
        'total_amount' => 100000,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'SP-MKH',
        'product_name' => 'SP MKH',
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

        expect($data['customer']['code'])->toBe('24042')
            ->and($data['customer']['external_id'])->toBe($owner->id);

        return true;
    });
});

it('khách không được gán tay thì đơn mang mã tự gán KH-{id}', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');
    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response(['status' => true], 200),
        // A produced order is already past the invoice milestone, so the HD signal fires too.
        '*/api/order-invoice' => Http::response(['status' => true], 200),
    ]);

    $owner = customerCodeShop('chua-gan');

    $order = Order::forceCreate([
        'code' => 'MKH-NULL',
        'user_id' => $owner->id,
        'status' => Order::STATUS_PRODUCED,
        'total_amount' => 50000,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'SP-MKH',
        'product_name' => 'SP MKH',
        'quantity' => 1,
        'base_price' => 50000,
        'line_total' => 50000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) use ($owner) {
        if (! str_ends_with($request->url(), '/order-sync')) {
            return false;
        }

        expect($request->data()['customer']['code'])->toBe('KH-'.$owner->id);

        return true;
    });
});
