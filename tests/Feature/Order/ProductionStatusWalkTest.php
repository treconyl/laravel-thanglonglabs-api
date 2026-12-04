<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Khoá quy tắc "đi qua từng trạng thái một" ở khâu sản xuất.
 *
 * Quy tắc hiện hành (xem ProductionStatusSync::targetStatus): đơn con đầu tiên
 * được In ấn hoặc CNC tích ⇒ 'in_production' ("Đã in / Chuẩn bị SX");
 * mọi đơn con đã CNC ⇒ 'produced'. Mốc 'printed' ("Đang in") vẫn phải có
 * trong timeline vì đơn đi qua nó chứ không nhảy cóc.
 *
 * Trước 21/08/2026 mọi đường đều gán thẳng 'produced', nên đơn nhảy một phát từ
 * 'Đang in' sang 'Đã sản xuất' và timeline mất trắng hai mốc giữa.
 */
function createWalkAdminUser(): User
{
    return User::query()->create([
        'name' => 'Admin Walk',
        'username' => 'admin-walk',
        'email' => 'admin-walk@example.com',
        'phone' => '0903337788',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);
}

function createWalkOwnerUser(string $suffix = ''): User
{
    return User::query()->create([
        'name' => 'Walk Owner'.$suffix,
        'username' => 'walk-owner'.$suffix,
        'email' => 'walk-owner'.$suffix.'@example.com',
        'phone' => '09077788'.$suffix,
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function createWalkOrder(User $owner, int $itemCount = 1, string $status = Order::STATUS_PRINTING): Order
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
        'shop_name' => 'Shop Walk',
        'delivery_name' => 'Khách giao hàng',
        'delivery_phone' => '0901111111',
        'delivery_address' => '123 Walk Street',
        'rush' => false,
        'color_test' => false,
        'split_delivery' => false,
    ]);

    for ($i = 1; $i <= $itemCount; $i++) {
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_code' => 'SKU-WALK-'.$i,
            'product_name' => 'Sản phẩm walk '.$i,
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

/** @return array<int, string> Trạng thái đã ghi vào timeline, theo đúng thứ tự. */
function walkLoggedStatuses(Order $order): array
{
    return OrderStatusLog::query()
        ->where('order_id', $order->id)
        ->orderBy('id')
        ->pluck('status')
        ->all();
}

it('đơn một đơn con vẫn đi qua đủ Đã in → Đang sản xuất → Đã sản xuất', function () {
    Sanctum::actingAs(createWalkAdminUser());
    $order = createWalkOrder(createWalkOwnerUser('1'), 1);
    $item = $order->items()->first();

    // Bộ phận In ấn tích: đơn đi qua 'Đang in' (printed) rồi dừng ở
    // 'Đã in / Chuẩn bị SX' (in_production), chưa tới 'Đã sản xuất'.
    $this->postJson("/api/v1/admin/orders/items/{$item->id}/toggle-print-confirm")->assertOk();
    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION);

    // Bộ phận CNC tích: cú tích này vừa là "đầu tiên" vừa là "cuối cùng", nhưng
    // đơn vẫn phải ghé 'Đang sản xuất' trước khi tới 'Đã sản xuất'.
    $this->postJson("/api/v1/admin/orders/items/{$item->id}/toggle-cnc-confirm")->assertOk();
    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);

    expect(walkLoggedStatuses($order))->toBe([
        Order::STATUS_PRINTED,
        Order::STATUS_IN_PRODUCTION,
        Order::STATUS_PRODUCED,
    ]);
});

it('In ấn tích đơn con đầu tiên là đơn sang Đã in / Chuẩn bị SX, ghi đủ mốc giữa', function () {
    Sanctum::actingAs(createWalkAdminUser());
    $order = createWalkOrder(createWalkOwnerUser('2'), 2);
    $items = $order->items()->orderBy('id')->get();

    $this->postJson("/api/v1/admin/orders/items/{$items[0]->id}/toggle-print-confirm")->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION)
        ->and(walkLoggedStatuses($order))->toBe([
            Order::STATUS_PRINTED,
            Order::STATUS_IN_PRODUCTION,
        ]);
});

it('CNC tích chưa đủ đơn con thì đơn vẫn ở Đã in / Chuẩn bị SX, chưa phải Đã sản xuất', function () {
    Sanctum::actingAs(createWalkAdminUser());
    $order = createWalkOrder(createWalkOwnerUser('3'), 2);
    $items = $order->items()->orderBy('id')->get();

    foreach ($items as $item) {
        $this->postJson("/api/v1/admin/orders/items/{$item->id}/toggle-print-confirm")->assertOk();
    }
    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION);

    $this->postJson("/api/v1/admin/orders/items/{$items[0]->id}/toggle-cnc-confirm")->assertOk();
    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION);

    $this->postJson("/api/v1/admin/orders/items/{$items[1]->id}/toggle-cnc-confirm")->assertOk();
    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);

    expect(walkLoggedStatuses($order))->toBe([
        Order::STATUS_PRINTED,
        Order::STATUS_IN_PRODUCTION,
        Order::STATUS_PRODUCED,
    ]);
});

it('kéo thẳng trên bảng từ Đang in tới Đã sản xuất vẫn ghi đủ hai mốc giữa', function () {
    Sanctum::actingAs(createWalkAdminUser());
    $order = createWalkOrder(createWalkOwnerUser('4'), 1);

    // Xác nhận đủ hai bộ phận bằng tay để qua được cổng chặn của setStatus,
    // nhưng giữ đơn ở 'Đang in' để kiểm đúng đoạn kéo thả.
    $order->items()->update([
        'print_confirmed_by' => 1,
        'print_confirmed_at' => now(),
        'cnc_confirmed_by' => 1,
        'cnc_confirmed_at' => now(),
    ]);
    Order::query()->whereKey($order->id)->update(['status' => Order::STATUS_PRINTING]);
    OrderStatusLog::query()->where('order_id', $order->id)->delete();

    $this->postJson("/api/v1/admin/orders/{$order->id}/status", [
        'status' => Order::STATUS_PRODUCED,
    ])->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED)
        ->and(walkLoggedStatuses($order))->toBe([
            Order::STATUS_PRINTED,
            Order::STATUS_IN_PRODUCTION,
            Order::STATUS_PRODUCED,
        ]);
});

it('không kéo ngược đơn đã rời khâu sản xuất', function () {
    Sanctum::actingAs(createWalkAdminUser());
    $order = createWalkOrder(createWalkOwnerUser('5'), 1, Order::STATUS_DELIVERING);
    $item = $order->items()->first();

    $this->postJson("/api/v1/admin/orders/items/{$item->id}/toggle-print-confirm")->assertOk();
    $this->postJson("/api/v1/admin/orders/items/{$item->id}/toggle-cnc-confirm")->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_DELIVERING)
        ->and(walkLoggedStatuses($order))->toBe([]);
});
