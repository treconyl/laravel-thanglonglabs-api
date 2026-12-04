<?php

use App\Events\Order\OrderStatusChanged;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

/**
 * Regression: trước 2026-07-28 `OrderStatusChanged` chỉ được dispatch TAY đúng 1
 * chỗ (shipper xác nhận giao) nên listener SyncCheckedOrder gần như không chạy →
 * 104 đơn đã qua CHECKED mà phần mềm kế toán không có hoá đơn.
 *
 * Giờ OrderObserver::updated bắn event cho MỌI đường đổi trạng thái.
 */
function createStatusEventUser(): User
{
    $user = User::query()->create([
        'name' => 'Status Event User',
        'username' => 'status-event-user',
        'email' => 'status-event@example.com',
        'phone' => '0907333222',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    return $user->fresh();
}

function createStatusEventOrder(string $status = Order::STATUS_IN_PRODUCTION): Order
{
    return Order::query()->create([
        'code' => 'OD'.substr(md5($status.uniqid()), 0, 8),
        'user_id' => createStatusEventUser()->id,
        'status' => $status,
        'total_amount' => 100000,
    ]);
}

it('dispatches OrderStatusChanged whenever the status column changes', function () {
    $order = createStatusEventOrder();

    Event::fake([OrderStatusChanged::class]);

    $order->status = Order::STATUS_PRODUCED;
    $order->save();

    Event::assertDispatched(
        OrderStatusChanged::class,
        fn (OrderStatusChanged $event) => $event->order->is($order)
            && $event->previousStatus === Order::STATUS_IN_PRODUCTION
            && $event->newStatus === Order::STATUS_PRODUCED
    );
});

it('does not dispatch OrderStatusChanged when the status is untouched', function () {
    $order = createStatusEventOrder();

    Event::fake([OrderStatusChanged::class]);

    $order->total_amount = 250000;
    $order->save();

    Event::assertNotDispatched(OrderStatusChanged::class);
});

it('dispatches on every step of the pipeline, not just delivered', function () {
    // Đường tự động `maybeAdvanceToProduced()` và admin setStatus/advanceStatus
    // đều chỉ save() — đúng cái mà bản cũ bỏ sót.
    $order = createStatusEventOrder(Order::STATUS_PRINTED);

    Event::fake([OrderStatusChanged::class]);

    foreach ([Order::STATUS_IN_PRODUCTION, Order::STATUS_PRODUCED, Order::STATUS_DELIVERING] as $next) {
        $order->status = $next;
        $order->save();
    }

    Event::assertDispatchedTimes(OrderStatusChanged::class, 3);
});
