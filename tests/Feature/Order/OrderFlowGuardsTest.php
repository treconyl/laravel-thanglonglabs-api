<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\Role;
use App\Models\User;
use App\Services\Order\ProductionStatusSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Order-flow round (docs/handover/order-flow-mismatches.md): API-03 (payment hold on the
 * workshop frame signal and the scan app), API-04 (forward writers walk step by step),
 * API-19 (delivery auto-confirm stays on the delivered order, no fixed actor), DES-03.
 */
beforeEach(function () {
    Http::fake();
    config(['services.workshop.callback_token' => 'flow-guard-token']);
});

function flowUser(string $isStaff = User::IS_USER, ?string $roleName = null): User
{
    $user = User::query()->create([
        'name' => 'Flow '.fake()->unique()->numerify('####'),
        'username' => 'flow-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('09########'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'email_verified_at' => now(),
    ]);

    if ($roleName !== null) {
        $role = Role::query()->firstOrCreate(['name' => $roleName], ['description' => $roleName]);
        $user->roles()->attach($role->id);
    }

    return $user->fresh();
}

/** @param array<string, mixed> $attributes */
function flowOrder(string $status, array $attributes = [], array $itemAttributes = []): Order
{
    $order = Order::forceCreate([
        'user_id' => $attributes['user_id'] ?? flowUser()->id,
        'code' => 'FG'.fake()->unique()->numerify('######'),
        'status' => $status,
        'total_amount' => 100000,
        ...$attributes,
    ]);

    OrderItem::query()->forceCreate([
        'order_id' => $order->id,
        'product_code' => 'SKU-FLOW',
        'product_name' => 'Sản phẩm flow',
        'width_cm' => 20,
        'height_cm' => 30,
        'base_price' => 100000,
        'quantity' => 1,
        'line_total' => 100000,
        'status' => $status,
        'images' => [],
        ...$itemAttributes,
    ]);

    return $order->fresh('items');
}

function flowHeldOrder(string $status = Order::STATUS_CREATED): Order
{
    return flowOrder($status, ['payment_required_before_production' => true, 'payment_confirmed' => false]);
}

/** @return array<int, string> */
function flowLoggedStatuses(Order $order): array
{
    return OrderStatusLog::query()->where('order_id', $order->id)->orderBy('id')->pluck('status')->all();
}

function postGhepKhung(string $code)
{
    return test()->withHeader('X-WORKSHOP-TOKEN', 'flow-guard-token')
        ->postJson('/api/workshop/order-in-ghep-khung', ['order_codes' => $code]);
}

it('API-03: the frame signal leaves an unpaid order and its items untouched, noting it once', function (bool $byItemCode) {
    $order = flowHeldOrder();
    $item = $order->items->first();
    $code = $byItemCode ? "{$order->code}-ITEM{$item->id}" : $order->code;

    postGhepKhung($code)->assertOk()->assertJsonPath('result.updated_orders', 0);
    postGhepKhung($code)->assertOk();

    expect($order->fresh()->status)->toBe(Order::STATUS_CREATED)
        ->and($item->fresh()->status)->toBe(Order::STATUS_CREATED)
        ->and(OrderStatusLog::query()->where('order_id', $order->id)->where('note', Order::PAYMENT_HOLD_READY_NOTE)->count())->toBe(1);
})->with(['order code' => false, 'item code' => true]);

it('API-04: the frame signal walks created -> printing -> printed, one log per step', function (bool $byItemCode) {
    $order = flowOrder(Order::STATUS_CREATED);
    $code = $byItemCode ? "{$order->code}-ITEM{$order->items->first()->id}" : $order->code;

    postGhepKhung($code)->assertOk()->assertJsonPath('result.updated_orders', 1);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTED)
        ->and(flowLoggedStatuses($order))->toBe([Order::STATUS_PRINTING, Order::STATUS_PRINTED])
        ->and(OrderStatusLog::query()->where('order_id', $order->id)->latest('id')->value('note'))
        ->toBe('Đã ghép mâm in (_DONE), chuyển sang trạng thái Đang in');
})->with(['order code' => false, 'item code' => true]);

it('API-03: the scan app refuses print, complete and deliver on an unpaid order', function (string $role, ?string $action) {
    $order = flowHeldOrder(Order::STATUS_PRINTING);
    $item = $order->items->first();
    Sanctum::actingAs(flowUser(User::IS_STAFF, $role));

    foreach ([$order->code, "{$order->code}-ITEM{$item->id}"] as $code) {
        $this->postJson('/api/v1/user/orders/scan-item', array_filter(['code' => $code, 'action' => $action]))
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', Order::PAYMENT_HOLD_MESSAGE);
    }

    $item->refresh();
    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTING)
        ->and($item->print_confirmed_by)->toBeNull()
        ->and($item->cnc_confirmed_by)->toBeNull()
        ->and(flowLoggedStatuses($order))->toBe([]);
})->with([
    'print' => [User::ROLE_ADMIN, 'print'],
    'complete' => [User::ROLE_ADMIN, 'complete'],
    'deliver (counter)' => ['Quầy', null],
]);

it('API-04: a print scan walks a created order through every step to in_production', function (bool $byItemCode) {
    $order = flowOrder(Order::STATUS_CREATED);
    $code = $byItemCode ? "{$order->code}-ITEM{$order->items->first()->id}" : $order->code;
    Sanctum::actingAs(flowUser(User::IS_STAFF, User::ROLE_ADMIN));

    $this->postJson('/api/v1/user/orders/scan-item', ['code' => $code, 'action' => 'print'])
        ->assertOk()->assertJsonPath('status', true);

    expect($order->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION)
        ->and(flowLoggedStatuses($order))->toBe([Order::STATUS_PRINTING, Order::STATUS_PRINTED, Order::STATUS_IN_PRODUCTION]);
})->with(['order code' => false, 'item code' => true]);

it('API-04: a complete scan walks a printing order through every step to produced', function () {
    $order = flowOrder(Order::STATUS_PRINTING);
    Sanctum::actingAs(flowUser(User::IS_STAFF, User::ROLE_ADMIN));

    $this->postJson('/api/v1/user/orders/scan-item', ['code' => $order->code, 'action' => 'complete'])
        ->assertOk()->assertJsonPath('status', true);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED)
        ->and(flowLoggedStatuses($order))->toBe([Order::STATUS_PRINTED, Order::STATUS_IN_PRODUCTION, Order::STATUS_PRODUCED]);
});

it('API-19: a counter delivery scan never touches the same customer\'s other orders', function () {
    $owner = flowUser();
    $order = flowOrder(Order::STATUS_PRODUCED, ['user_id' => $owner->id], ['cnc_confirmed_by' => $owner->id, 'status' => OrderItem::STATUS_PRODUCED]);
    // Print-confirmed album item of another open order: the old code auto-CNC'd it.
    $other = flowOrder(Order::STATUS_IN_PRODUCTION, ['user_id' => $owner->id], [
        'product_name' => 'Album cưới', 'product_code' => 'ALB01', 'status' => OrderItem::STATUS_IN_PRODUCTION,
        'print_confirmed_by' => $owner->id, 'print_confirmed_at' => now(),
    ]);
    Sanctum::actingAs(flowUser(User::IS_STAFF, 'Quầy'));

    $this->postJson('/api/v1/user/orders/scan-item', ['code' => $order->code])->assertOk()->assertJsonPath('status', true);

    $otherItem = $other->items->first()->fresh();
    expect($order->fresh()->status)->toBe(Order::STATUS_DELIVERING)
        ->and($other->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION)
        ->and($otherItem->cnc_confirmed_by)->toBeNull()
        ->and($otherItem->status)->toBe(OrderItem::STATUS_IN_PRODUCTION);
});

it('API-19: walking to delivering confirms only this order, with no fixed actor when nobody is signed in', function () {
    $owner = flowUser();
    $order = flowOrder(Order::STATUS_PRODUCED, ['user_id' => $owner->id]);
    $other = flowOrder(Order::STATUS_IN_PRODUCTION, ['user_id' => $owner->id], [
        'product_name' => 'Album cưới', 'product_code' => 'ALB01', 'status' => OrderItem::STATUS_IN_PRODUCTION,
        'print_confirmed_by' => $owner->id, 'print_confirmed_at' => now(),
    ]);

    expect((new ProductionStatusSync)->walkTo($order, Order::STATUS_DELIVERING))->toBeTrue();

    $item = $order->items->first()->fresh();
    expect($item->status)->toBe(OrderItem::STATUS_PRODUCED)
        ->and($item->cnc_confirmed_by)->toBeNull()
        ->and($item->cnc_confirmed_at)->not->toBeNull()
        ->and(OrderStatusLog::query()->where('order_id', $order->id)->latest('id')->value('note'))
        ->toContain(ProductionStatusSync::SYSTEM_CONFIRMED_NOTE)
        ->and($other->items->first()->fresh()->cnc_confirmed_by)->toBeNull()
        ->and($other->fresh()->status)->toBe(Order::STATUS_IN_PRODUCTION);
});

it('API-19: the signed-in staff member is the actor of the delivery auto-confirm', function () {
    $staff = flowUser(User::IS_STAFF, User::ROLE_ADMIN);
    $order = flowOrder(Order::STATUS_PRODUCED);
    Sanctum::actingAs($staff);

    (new ProductionStatusSync)->walkTo($order, Order::STATUS_DELIVERING);

    expect($order->items->first()->fresh()->cnc_confirmed_by)->toBe($staff->id)
        ->and(OrderStatusLog::query()->where('order_id', $order->id)->latest('id')->value('note'))
        ->not->toContain(ProductionStatusSync::SYSTEM_CONFIRMED_NOTE);
});

it('DES-03: the customer order list filters by one status or by several, and rejects unknown keys', function () {
    $owner = flowUser();
    $printing = flowOrder(Order::STATUS_PRINTING, ['user_id' => $owner->id]);
    $printed = flowOrder(Order::STATUS_PRINTED, ['user_id' => $owner->id]);
    $delivered = flowOrder(Order::STATUS_DELIVERED, ['user_id' => $owner->id]);
    Sanctum::actingAs($owner);

    $ids = fn (string $query) => collect($this->getJson('/api/v1/user/orders?'.$query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

    expect($ids('status=printing'))->toBe([$printing->id])
        ->and($ids('status[]=printing&status[]=printed'))->toBe([$printing->id, $printed->id])
        ->and($ids(''))->toBe([$printing->id, $printed->id, $delivered->id]);

    $this->getJson('/api/v1/user/orders?status[]=printing&status[]=bogus')->assertStatus(422);
    $this->getJson('/api/v1/user/orders?status=bogus')->assertStatus(422);
});
