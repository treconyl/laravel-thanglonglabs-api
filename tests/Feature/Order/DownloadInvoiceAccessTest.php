<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * 3 guard của hoá đơn PDF (`GET /v1/user/orders/{id}/invoice`):
 *  1. KHÔNG chặn theo trạng thái nữa — xem được ngay từ lúc tạo đơn (2026-07-28).
 *  2. Trừ đơn `cancelled` / `failed`.
 *  3. CHỈ tài khoản chủ cửa hàng; nhân viên (sub-account) bị chặn ở SERVER,
 *     không chỉ ẩn nút.
 */
function createInvoiceOwner(string $suffix = ''): User
{
    $user = User::query()->create([
        'name' => 'Invoice Owner'.$suffix,
        'username' => 'invoice-owner'.$suffix,
        'email' => 'invoice-owner'.$suffix.'@example.com',
        'phone' => '090711'.str_pad((string) (1000 + strlen($suffix)), 4, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    return $user->fresh();
}

function createInvoiceStaffOf(User $owner, string $suffix = ''): User
{
    $staff = User::query()->create([
        'name' => 'Invoice Staff'.$suffix,
        'username' => 'invoice-staff'.$suffix,
        'email' => 'invoice-staff'.$suffix.'@example.com',
        'phone' => '09071122'.str_pad((string) (20 + strlen($suffix)), 2, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
        'parent_user_id' => $owner->id,
    ]);

    return $staff->fresh();
}

function createInvoiceOrder(User $owner, string $status = Order::STATUS_CREATED): Order
{
    return Order::query()->create([
        'code' => 'OD'.substr(md5($owner->id.$status.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => $status,
        'total_amount' => 500000,
    ]);
}

it('lets the shop owner pull the invoice right after the order is created', function () {
    $owner = createInvoiceOwner();
    $order = createInvoiceOrder($owner, Order::STATUS_CREATED);

    Sanctum::actingAs($owner);

    $response = test()->get('/api/v1/user/orders/'.$order->id.'/invoice');

    // Trả thẳng PDF, không phải JSON lỗi.
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');
});

it('blocks a staff sub-account from the invoice of an order it created itself', function () {
    $owner = createInvoiceOwner('-2');
    $staff = createInvoiceStaffOf($owner);

    // Đơn do CHÍNH nhân viên tạo → lọt qua `visibleOrderUserIds()`, nên đây mới là
    // ca chạm đúng vào guard "chỉ chủ cửa hàng mới xem hoá đơn".
    $order = createInvoiceOrder($staff, Order::STATUS_PRODUCED);

    Sanctum::actingAs($staff);

    test()->getJson('/api/v1/user/orders/'.$order->id.'/invoice')
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Chỉ tài khoản chủ cửa hàng mới xem được hoá đơn.');
});

it('hides the invoice of the shop owner order from a staff sub-account', function () {
    $owner = createInvoiceOwner('-4');
    $staff = createInvoiceStaffOf($owner, '-4');
    $order = createInvoiceOrder($owner, Order::STATUS_PRODUCED);

    Sanctum::actingAs($staff);

    // Nhân viên KHÔNG thấy đơn của chủ (`visibleOrderUserIds()` chỉ trả id của chính
    // nhân viên) nên bị chặn sớm hơn một tầng, trả "not found" thay vì thông báo hoá đơn.
    test()->getJson('/api/v1/user/orders/'.$order->id.'/invoice')
        ->assertNotFound()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Không tìm thấy dữ liệu');
});

it('does not issue an invoice for a cancelled order', function () {
    $owner = createInvoiceOwner('-3');
    $order = createInvoiceOrder($owner, Order::STATUS_CANCELLED);

    Sanctum::actingAs($owner);

    test()->getJson('/api/v1/user/orders/'.$order->id.'/invoice')
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Đơn đã huỷ nên không phát hành hoá đơn.');
});
