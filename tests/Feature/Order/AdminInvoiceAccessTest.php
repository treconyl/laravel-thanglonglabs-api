<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * KHOÁ quyền đọc hoá đơn của `GET /api/v1/user/orders/{id}/invoice`.
 *
 * Màn Admin (`admin`) cố ý KHÔNG có endpoint hoá đơn riêng — nó gọi
 * thẳng route này qua proxy `api/admin/orders/[id]/invoice`, đúng cách nó vẫn gọi
 * `user/orders/scan-item`. Nghĩa là quyền của Admin phụ thuộc HOÀN TOÀN vào hai
 * cổng dưới đây, và nếu ai đó siết chúng lại thì nút "Xem hoá đơn" bên Admin sẽ
 * chết CÂM (bấm ra JSON lỗi thay vì PDF) mà không một test nào bắt được:
 *
 *   1. `User::visibleOrderUserIds()` trả `null` cho `is_staff = staff`
 *      ⇒ query KHÔNG lọc theo `user_id` ⇒ nhân sự tìm được đơn của mọi khách.
 *   2. `User::isOwnerAccount()` — chặn NHÂN VIÊN của shop (sub-account) xem giá trị
 *      hoá đơn. Tài khoản nhân sự có `parent_user_id` NULL (cột đó chỉ được gán ở
 *      `TeamMemberController`) nên đi qua được cổng này.
 *
 * Các ca dưới đây khoá cả hai chiều: nhân sự PHẢI qua, nhân viên shop PHẢI bị chặn.
 */
function createInvoiceAccessUser(string $suffix, string $isStaff, ?int $parentUserId = null): User
{
    return User::query()->create([
        'name' => 'Invoice Access '.$suffix,
        'username' => 'invoice-access-'.$suffix,
        'email' => 'invoice-access-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0918000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'parent_user_id' => $parentUserId,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

function createInvoiceAccessOrder(User $owner, string $status = Order::STATUS_PRINTING): Order
{
    $order = Order::query()->create([
        'code' => 'IA'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => $status,
        'total_amount' => 350000,
        'rush' => false,
        'rush_surcharge' => 0,
    ]);

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_code' => 'IATEST1',
        'product_name' => 'San pham kiem tra hoa don',
        'base_price' => 175000,
        'quantity' => 2,
        'included_quantity' => 1,
        'uploaded_quantity' => 1,
        'extra_quantity' => 0,
        'extra_image_price' => 175000,
        'line_total' => 350000,
    ]);

    return $order->fresh();
}

it('nhân sự (admin) mở được hoá đơn của đơn thuộc về khách khác', function () {
    $customer = createInvoiceAccessUser('owner-a', User::IS_USER);
    $order = createInvoiceAccessOrder($customer);

    $staff = createInvoiceAccessUser('staff-a', User::IS_STAFF);
    Sanctum::actingAs($staff);

    $response = test()->get('/api/v1/user/orders/'.$order->id.'/invoice');

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');
});

it('nhân sự mở được hoá đơn đơn ĐANG IN — đúng trạng thái nút Admin hay dùng', function () {
    $customer = createInvoiceAccessUser('owner-printing', User::IS_USER);
    $order = createInvoiceAccessOrder($customer, Order::STATUS_PRINTING);

    Sanctum::actingAs(createInvoiceAccessUser('staff-printing', User::IS_STAFF));

    $response = test()->get('/api/v1/user/orders/'.$order->id.'/invoice');

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');
});

it('chủ cửa hàng vẫn mở được hoá đơn của chính mình — không phá hành vi cũ', function () {
    $customer = createInvoiceAccessUser('owner-self', User::IS_USER);
    $order = createInvoiceAccessOrder($customer);

    Sanctum::actingAs($customer);

    $response = test()->get('/api/v1/user/orders/'.$order->id.'/invoice');

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');
});

it('nhân viên của shop (sub-account) VẪN bị chặn xem hoá đơn', function () {
    $owner = createInvoiceAccessUser('owner-team', User::IS_USER);
    $order = createInvoiceAccessOrder($owner);

    $member = createInvoiceAccessUser('member-team', User::IS_USER, $owner->id);
    Sanctum::actingAs($member);

    $response = test()->get('/api/v1/user/orders/'.$order->id.'/invoice');

    // `apiResponse()` trả HTTP 200 kèm `status=false` — đó chính là lý do route proxy
    // bên Admin phải soi Content-Type chứ không tin mỗi `response.ok`.
    expect($response->headers->get('content-type'))->not->toContain('application/pdf');
    $response->assertJsonPath('status', false);
});

it('đơn đã huỷ thì KHÔNG phát hành hoá đơn, kể cả cho nhân sự', function () {
    $customer = createInvoiceAccessUser('owner-cancelled', User::IS_USER);
    $order = createInvoiceAccessOrder($customer, Order::STATUS_CANCELLED);

    Sanctum::actingAs(createInvoiceAccessUser('staff-cancelled', User::IS_STAFF));

    $response = test()->get('/api/v1/user/orders/'.$order->id.'/invoice');

    expect($response->headers->get('content-type'))->not->toContain('application/pdf');
    $response->assertJsonPath('status', false);
});
