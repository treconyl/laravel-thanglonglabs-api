<?php

use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Mốc `created` mang nhãn "Nhận và xử lý ảnh" — gộp việc nhận đơn với việc AI xử lý
 * ảnh — nên timeline phải ghi "Hệ thống" thay vì tên khách. Dấu vết `user_id` trong
 * `order_status_logs` KHÔNG được đổi: đó là chỗ duy nhất biết đơn nào admin tạo hộ.
 */
function createActorNameUser(string $name, string $slug): User
{
    return User::query()->create([
        'name' => $name,
        'username' => $slug,
        'email' => $slug.'@example.com',
        'phone' => fake()->unique()->numerify('0918000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'email_verified_at' => now(),
    ]);
}

function createActorNameOrder(User $owner): Order
{
    Bus::fake();

    return Order::query()->create([
        'code' => 'OD'.fake()->unique()->numerify('########'),
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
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
}

/**
 * @return array<int, array<string, mixed>>
 */
function fetchStatusLogs(User $actingAs, Order $order): array
{
    Sanctum::actingAs($actingAs);

    $response = test()->getJson('/api/v1/user/orders/'.$order->id);
    $response->assertOk();

    return $response->json('result.status_logs');
}

it('shows "Hệ thống" on the intake step when the customer placed the order', function () {
    $owner = createActorNameUser('Ảnh Viện MEMORY', 'memory-owner');
    $order = createActorNameOrder($owner);

    $log = OrderStatusLog::create([
        'order_id' => $order->id,
        'status' => Order::STATUS_CREATED,
        'user_id' => $owner->id,
        'note' => 'Đơn hàng mới được tạo.',
    ]);

    $logs = fetchStatusLogs($owner, $order);

    expect($logs)->toHaveCount(1)
        ->and($logs[0]['user_name'])->toBe('Hệ thống')
        // Dấu vết người bấm nút vẫn còn nguyên, chỉ đổi cách hiển thị.
        ->and($logs[0]['user_id'])->toBe($owner->id)
        ->and($log->fresh()->user_id)->toBe($owner->id);
});

it('shows "Hệ thống" on an intake log written by the system itself', function () {
    $owner = createActorNameUser('Chủ đơn', 'system-log-owner');
    $order = createActorNameOrder($owner);

    OrderStatusLog::create([
        'order_id' => $order->id,
        'status' => Order::STATUS_CREATED,
        'user_id' => null,
        'note' => 'Workshop xử lý ảnh thất bại.',
    ]);

    $logs = fetchStatusLogs($owner, $order);

    expect($logs[0]['user_name'])->toBe('Hệ thống')
        ->and($logs[0]['user_id'])->toBeNull();
});

it('keeps the real staff name on the intake step when an admin created the order on behalf', function () {
    $owner = createActorNameUser('Khách được tạo hộ', 'proxy-owner');
    $staff = createActorNameUser('Nhân viên Lan', 'proxy-staff');
    $order = createActorNameOrder($owner);

    OrderStatusLog::create([
        'order_id' => $order->id,
        'status' => Order::STATUS_CREATED,
        'user_id' => $staff->id,
        'note' => 'Đơn hàng mới được tạo. Đơn hàng được Nhân viên Lan tạo hộ.',
    ]);

    $logs = fetchStatusLogs($owner, $order);

    expect($logs[0]['user_name'])->toBe('Nhân viên Lan')
        ->and($logs[0]['user_id'])->toBe($staff->id);
});

it('leaves every other status step showing the person who pressed the button', function () {
    $owner = createActorNameUser('Chủ đơn khác', 'other-status-owner');
    $staff = createActorNameUser('Nhân viên Hùng', 'other-status-staff');
    $order = createActorNameOrder($owner);

    OrderStatusLog::create([
        'order_id' => $order->id,
        'status' => Order::STATUS_CREATED,
        'user_id' => $owner->id,
        'note' => 'Đơn hàng mới được tạo.',
    ]);
    OrderStatusLog::create([
        'order_id' => $order->id,
        'status' => Order::STATUS_IN_PRODUCTION,
        'user_id' => $staff->id,
        'note' => Order::getStatusNote(Order::STATUS_IN_PRODUCTION),
    ]);

    $logs = fetchStatusLogs($owner, $order);

    expect($logs)->toHaveCount(2)
        ->and($logs[0]['user_name'])->toBe('Hệ thống')
        ->and($logs[1]['user_name'])->toBe('Nhân viên Hùng');
});
