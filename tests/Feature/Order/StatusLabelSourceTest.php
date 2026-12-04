<?php

use App\Models\Order;
use App\Models\User;
use App\Services\Notifications\UserNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('labels quick-search orders and items from Order::statusMeta()', function () {
    $customer = User::factory()->create(['username' => fake()->unique()->userName()]);
    $orderId = DB::table('orders')->insertGetId([
        'code' => 'ZQ7781', 'shop_name' => 'zq7781', 'user_id' => $customer->id, 'status' => Order::STATUS_IN_PRODUCTION,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('order_items')->insert([
        'order_id' => $orderId, 'product_name' => 'Item', 'status' => Order::STATUS_PRINTING,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Sanctum::actingAs(User::factory()->create(['username' => 'qs-staff', 'is_staff' => User::IS_STAFF, 'status' => User::ACTIVE]));

    $res = $this->getJson('/api/admin/orders/quick-status-search?q=ZQ7781');
    $order = collect($res->assertOk()->json('orders'))->firstWhere('code', 'ZQ7781');

    expect($order['status_label'])->toBe(Order::statusLabel(Order::STATUS_IN_PRODUCTION))
        ->and($order['items'][0]['status_label'])->toBe(Order::statusLabel('printed'));
});

it('titles status notifications with the Order::statusMeta() label', function () {
    $user = User::factory()->create(['username' => fake()->unique()->userName()]);
    $order = Order::query()->create(['code' => 'OD-NOTIF-1', 'user_id' => $user->id, 'status' => Order::STATUS_IN_PRODUCTION]);

    app(UserNotificationService::class)->orderStatusChanged($order, Order::STATUS_IN_PRODUCTION);

    expect($user->notifications()->get()->pluck('data.title')->all())
        ->toContain('Đơn #OD-NOTIF-1: '.Order::statusLabel(Order::STATUS_IN_PRODUCTION));
});
