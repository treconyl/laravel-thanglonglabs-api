<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createCheckAdminUser(): User
{
    return User::query()->create([
        'name' => 'Admin Check',
        'username' => 'admin-check',
        'email' => 'admin-check@example.com',
        'phone' => '0903334455',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);
}

function createCheckOwnerUser(string $suffix = ''): User
{
    return User::query()->create([
        'name' => 'Check Owner'.$suffix,
        'username' => 'check-owner'.$suffix,
        'email' => 'check-owner'.$suffix.'@example.com',
        'phone' => '09055566'.$suffix,
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function createCheckOrder(User $owner, int $itemCount = 2, string $status = Order::STATUS_IN_PRODUCTION): Order
{
    // Đuôi mã đơn chạy theo BỘ ĐẾM chứ không random: `mt_rand()` chỉ cho 4 ký tự hex,
    // mà `ymdHis` thì cả test dựng nhiều đơn đều rơi vào CÙNG một giây ⇒ chỗ duy nhất
    // chống trùng UNIQUE `orders.code` là 4 ký tự đó. Bộ đếm thì trùng là không thể.
    static $seq = 0;
    $seq++;

    $order = Order::query()->create([
        'code' => 'OD'.now()->format('ymdHis').str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'user_id' => $owner->id,
        'status' => $status,
        'sort_order' => 1,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'customer_name' => $owner->name,
        'customer_phone' => $owner->phone,
        'shop_name' => 'Shop Test',
        'delivery_name' => 'Khách giao hàng',
        'delivery_phone' => '0901111111',
        'delivery_address' => '123 Test Street',
        'rush' => false,
        'color_test' => false,
        'split_delivery' => false,
    ]);

    for ($i = 1; $i <= $itemCount; $i++) {
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_code' => 'SKU-CHK-'.$i,
            'product_name' => 'Sản phẩm check '.$i,
            'width_cm' => 20,
            'height_cm' => 30,
            'base_price' => 100000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 1,
            'extra_quantity' => 0,
            'extra_image_price' => 0,
            'line_total' => 100000,
            'status' => $status,
            'has_stand' => false,
            'stand_price' => 0,
            'box_price' => 0,
            'images' => [],
        ]);
    }

    return $order->fresh();
}

it('blocks admin advancing in_production to produced when items are not confirmed', function () {
    $admin = createCheckAdminUser();
    $order = createCheckOrder(createCheckOwnerUser(), 2);

    Sanctum::actingAs($admin);
    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/next-status");

    $response->assertOk()->assertJsonPath('status', false);
    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION);
});

it('blocks admin setStatus to produced when items are not confirmed', function () {
    $admin = createCheckAdminUser();
    $order = createCheckOrder(createCheckOwnerUser('-2'), 2);

    Sanctum::actingAs($admin);
    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/status", [
        'status' => Order::STATUS_PRODUCED,
    ]);

    $response->assertOk()->assertJsonPath('status', false);
    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION);
});

it('lets admin advance to produced once every item is confirmed', function () {
    $admin = createCheckAdminUser();
    $order = createCheckOrder(createCheckOwnerUser('-3'), 2);

    $order->items()->update([
        'print_confirmed_by' => $admin->id,
        'print_confirmed_at' => now(),
        'cnc_confirmed_by' => $admin->id,
        'cnc_confirmed_at' => now(),
    ]);

    Sanctum::actingAs($admin);
    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/next-status");

    $response->assertOk()->assertJsonPath('status', true);
    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);
});

it('auto-advances to produced only after the last item confirmation via admin toggles', function () {
    $admin = createCheckAdminUser();
    $order = createCheckOrder(createCheckOwnerUser('-4'), 2);
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);

    // Xác nhận 3/4 → vẫn chưa đủ, đơn đứng yên ở in_production.
    $this->postJson("/api/v1/admin/orders/items/{$items[0]->id}/toggle-print-confirm")->assertOk();
    $this->postJson("/api/v1/admin/orders/items/{$items[0]->id}/toggle-cnc-confirm")->assertOk();
    $this->postJson("/api/v1/admin/orders/items/{$items[1]->id}/toggle-print-confirm")
        ->assertOk()
        ->assertJsonPath('result.order_status', Order::STATUS_IN_PRODUCTION);
    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION);

    // Xác nhận nốt CNC đơn con cuối → đủ → tự lên 'Đã sản xuất'.
    $this->postJson("/api/v1/admin/orders/items/{$items[1]->id}/toggle-cnc-confirm")
        ->assertOk()
        ->assertJsonPath('result.order_status', Order::STATUS_PRODUCED);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);
    expect(OrderStatusLog::where('order_id', $order->id)->where('status', Order::STATUS_PRODUCED)->exists())->toBeTrue();
});

it('confirms both print and cnc in one tap via user toggle-confirm and auto-advances to produced', function () {
    $owner = createCheckOwnerUser('-6');
    $order = createCheckOrder($owner, 2);
    $items = $order->items()->orderBy('id')->get();

    // Thao tác xưởng trên /v1/user chỉ dành cho tài khoản nhân viên (khách thường bị 403).
    $staff = createCheckAdminUser();
    Sanctum::actingAs($staff);

    // Bấm 1 nút gộp cho đơn con đầu → xác nhận đủ In ấn + CNC nhưng còn 1 đơn con.
    $this->postJson("/api/v1/user/orders/items/{$items[0]->id}/toggle-confirm")
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.order_status', Order::STATUS_IN_PRODUCTION);

    $firstFresh = $items[0]->fresh();
    expect($firstFresh->print_confirmed_by)->toBe($staff->id);
    expect($firstFresh->cnc_confirmed_by)->toBe($staff->id);
    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION);

    // Bấm nốt đơn con cuối → đủ cả đơn → tự lên 'Đã sản xuất'.
    $this->postJson("/api/v1/user/orders/items/{$items[1]->id}/toggle-confirm")
        ->assertOk()
        ->assertJsonPath('result.order_status', Order::STATUS_PRODUCED);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);
});

it('un-confirms both parts when toggle-confirm is pressed again on a fully confirmed item', function () {
    $owner = createCheckOwnerUser('-7');
    $order = createCheckOrder($owner, 1);
    $item = $order->items()->first();

    $item->update([
        'print_confirmed_by' => $owner->id,
        'print_confirmed_at' => now(),
        'cnc_confirmed_by' => $owner->id,
        'cnc_confirmed_at' => now(),
    ]);

    // Thao tác xưởng trên /v1/user chỉ dành cho tài khoản nhân viên (khách thường bị 403).
    $staff = createCheckAdminUser();
    Sanctum::actingAs($staff);

    $this->postJson("/api/v1/user/orders/items/{$item->id}/toggle-confirm")
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.print_confirmed_by', null)
        ->assertJsonPath('result.cnc_confirmed_by', null);

    $fresh = $item->fresh();
    expect($fresh->print_confirmed_by)->toBeNull();
    expect($fresh->cnc_confirmed_by)->toBeNull();
});

it('confirms a sub-item and auto-advances to produced via user confirm-scan', function () {
    $owner = createCheckOwnerUser('-5');
    $order = createCheckOrder($owner, 2);
    $items = $order->items()->orderBy('id')->get();

    // Thao tác xưởng trên /v1/user chỉ dành cho tài khoản nhân viên (khách thường bị 403).
    $staff = createCheckAdminUser();
    Sanctum::actingAs($staff);

    // Quét đơn con đầu → xác nhận đủ In ấn + CNC nhưng đơn còn 1 đơn con chưa xác nhận.
    $this->postJson("/api/v1/user/orders/items/{$items[0]->id}/confirm-scan")
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.order_status', Order::STATUS_IN_PRODUCTION);
    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION);

    // Quét nốt đơn con cuối → đủ → tự lên 'Đã sản xuất'.
    $this->postJson("/api/v1/user/orders/items/{$items[1]->id}/confirm-scan")
        ->assertOk()
        ->assertJsonPath('result.order_status', Order::STATUS_PRODUCED);

    $items->each(function (OrderItem $item) {
        $fresh = $item->fresh();
        expect($fresh->print_confirmed_by)->not->toBeNull();
        expect($fresh->cnc_confirmed_by)->not->toBeNull();
    });
    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);
});

it('syncs production status via user toggle-print-confirm and toggle-cnc-confirm', function () {
    $owner = createCheckOwnerUser('-8');
    $order = createCheckOrder($owner, 1);
    $item = $order->items()->first();

    // Thao tác xưởng trên /v1/user chỉ dành cho tài khoản nhân viên (khách thường bị 403).
    $staff = createCheckAdminUser();
    Sanctum::actingAs($staff);

    $this->postJson("/api/v1/user/orders/items/{$item->id}/toggle-print-confirm")
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.order_status', Order::STATUS_IN_PRODUCTION);

    $this->postJson("/api/v1/user/orders/items/{$item->id}/toggle-cnc-confirm")
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.order_status', Order::STATUS_PRODUCED);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);
});

it('forbids a customer account from workshop confirmations on the user API', function (string $action) {
    $owner = createCheckOwnerUser('-9');
    $order = createCheckOrder($owner, 1);
    $item = $order->items()->first();

    Sanctum::actingAs($owner);

    $this->postJson("/api/v1/user/orders/items/{$item->id}/{$action}")->assertForbidden();

    $fresh = $item->fresh();
    expect($fresh->print_confirmed_by)->toBeNull()
        ->and($fresh->cnc_confirmed_by)->toBeNull();
})->with(['toggle-print-confirm', 'toggle-cnc-confirm', 'toggle-confirm', 'confirm-scan']);
