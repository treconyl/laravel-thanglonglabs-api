<?php

use App\Jobs\Order\SendOrderPushJob;
use App\Models\DeviceToken;
use App\Models\Order;
use App\Models\User;
use App\Services\Push\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

function orderPushUser(string $isStaff, string $name = 'User'): User
{
    return User::query()->create([
        'name' => $name,
        'username' => 'push-user-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0913000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'email_verified_at' => now(),
    ]);
}

function orderPushOrder(User $owner, array $attrs = []): Order
{
    return Order::query()->create(array_merge([
        'code' => 'OD'.fake()->unique()->numerify('######'),
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'unpaid',
        'total_amount' => 1560000,
    ], $attrs));
}

it('dispatches an order push when a new order is created', function () {
    Bus::fake();

    orderPushOrder(orderPushUser(User::IS_USER));

    Bus::assertDispatched(SendOrderPushJob::class);
});

it('does not dispatch an order push for split child orders', function () {
    $customer = orderPushUser(User::IS_USER);
    $parent = orderPushOrder($customer);

    Bus::fake();
    orderPushOrder($customer, ['parent_order_id' => $parent->id]);

    Bus::assertNotDispatched(SendOrderPushJob::class);
});

it('pushes only to staff tokens, excluding the order creator and customers', function () {
    $customer = orderPushUser(User::IS_USER, 'Khách A');
    $staff = orderPushUser(User::IS_STAFF, 'Nhân viên 1');
    $staffCreator = orderPushUser(User::IS_STAFF, 'Nhân viên tạo đơn');

    DeviceToken::query()->create(['user_id' => $customer->id, 'token' => 'tok-customer', 'platform' => 'ios']);
    DeviceToken::query()->create(['user_id' => $staff->id, 'token' => 'tok-staff', 'platform' => 'ios']);
    DeviceToken::query()->create(['user_id' => $staffCreator->id, 'token' => 'tok-creator', 'platform' => 'ios']);

    $order = orderPushOrder($staffCreator, ['code' => 'OD999111', 'customer_name' => 'Cô Dâu A']);

    $fcm = Mockery::mock(FcmService::class);
    $fcm->shouldReceive('isConfigured')->andReturnTrue();
    $fcm->shouldReceive('sendToTokens')
        ->once()
        ->withArgs(function (array $tokens, string $title, string $body, array $data, ?string $channelId) {
            return $tokens === ['tok-staff']
                && $title === 'Đơn hàng mới'
                && str_contains($body, 'OD999111')
                && str_contains($body, 'Cô Dâu A')
                && $data['type'] === 'new_order'
                && $channelId === 'orders';
        });

    (new SendOrderPushJob($order->id))->handle($fcm);
});

it('marks the push title as rush for rush orders', function () {
    $staff = orderPushUser(User::IS_STAFF, 'Nhân viên 1');
    DeviceToken::query()->create(['user_id' => $staff->id, 'token' => 'tok-staff', 'platform' => 'ios']);

    $order = orderPushOrder(orderPushUser(User::IS_USER), ['rush' => true]);

    $fcm = Mockery::mock(FcmService::class);
    $fcm->shouldReceive('isConfigured')->andReturnTrue();
    $fcm->shouldReceive('sendToTokens')
        ->once()
        ->withArgs(fn (array $tokens, string $title) => $title === 'Đơn hàng mới · GẤP');

    (new SendOrderPushJob($order->id))->handle($fcm);
});

it('does nothing when FCM is not configured', function () {
    $order = orderPushOrder(orderPushUser(User::IS_USER));

    $fcm = Mockery::mock(FcmService::class);
    $fcm->shouldReceive('isConfigured')->andReturnFalse();
    $fcm->shouldNotReceive('sendToTokens');

    (new SendOrderPushJob($order->id))->handle($fcm);
});
