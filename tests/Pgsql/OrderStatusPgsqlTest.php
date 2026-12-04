<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * The status columns are plain varchar on Postgres. A leftover CHECK (the old MySQL enum) once
 * refused `printed` / `produced` and broke the production flow; these tests write every status the
 * code knows about.
 *
 * @return array<int, string>
 */
function pgStatusConstants(string $class): array
{
    return collect((new ReflectionClass($class))->getConstants())
        ->filter(fn (mixed $value, string $name): bool => str_starts_with($name, 'STATUS_') && is_string($value))
        ->values()
        ->all();
}

function pgUser(string $handle, string $role = User::IS_USER): User
{
    return User::forceCreate([
        'name' => 'Pg '.$handle,
        'username' => 'pg-'.$handle,
        'email' => "pg-{$handle}@example.com",
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => $role,
        'email_verified_at' => now(),
    ]);
}

function pgOrder(User $owner, string $status, int $itemCount = 1): Order
{
    $order = Order::query()->create([
        'code' => 'ODPG'.$owner->id.'-'.$status,
        'user_id' => $owner->id,
        'status' => $status,
        'sort_order' => 1,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'customer_name' => $owner->name,
        'shop_name' => 'Shop Pg',
        'delivery_name' => 'Pg receiver',
        'delivery_phone' => '0901111111',
        'delivery_address' => '1 Pg Street',
        'rush' => false,
        'color_test' => false,
        'split_delivery' => false,
    ]);

    for ($i = 1; $i <= $itemCount; $i++) {
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_code' => 'SKU-PG-'.$i,
            'product_name' => 'Pg item '.$i,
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

it('runs against Postgres', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql');
});

it('stores every order and item status the code defines', function () {
    $orderStatuses = array_values(array_unique([...pgStatusConstants(Order::class), ...array_keys(Order::statusMeta())]));
    $itemStatuses = pgStatusConstants(OrderItem::class);
    expect($orderStatuses)->toContain(Order::STATUS_PRINTED, Order::STATUS_PRODUCED)
        ->and($itemStatuses)->toContain(OrderItem::STATUS_PRINTED, OrderItem::STATUS_PRODUCED);

    $order = pgOrder(pgUser('all'), Order::STATUS_CREATED);

    foreach ($orderStatuses as $status) {
        DB::table('orders')->where('id', $order->id)->update(['status' => $status]);
        DB::table('order_status_logs')->insert(['order_id' => $order->id, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }
    foreach ($itemStatuses as $status) {
        DB::table('order_items')->where('order_id', $order->id)->update(['status' => $status]);
    }

    expect(DB::table('order_status_logs')->where('order_id', $order->id)->pluck('status')->all())->toBe($orderStatuses)
        ->and(DB::table('order_items')->where('order_id', $order->id)->value('status'))->toBe(end($itemStatuses));
});

it('moves an order from printing to produced on the board, logging printed and in_production', function () {
    Sanctum::actingAs($admin = pgUser('admin', User::IS_STAFF));
    $order = pgOrder(pgUser('owner'), Order::STATUS_PRINTING);
    // Both departments confirmed, so setStatus lets the order leave production.
    $order->items()->update(['print_confirmed_by' => $admin->id, 'print_confirmed_at' => now(), 'cnc_confirmed_by' => $admin->id, 'cnc_confirmed_at' => now()]);
    OrderStatusLog::query()->where('order_id', $order->id)->delete();

    $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => Order::STATUS_PRODUCED])->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED)
        ->and(OrderStatusLog::query()->where('order_id', $order->id)->orderBy('id')->pluck('status')->all())
        ->toBe([Order::STATUS_PRINTED, Order::STATUS_IN_PRODUCTION, Order::STATUS_PRODUCED]);
});
