<?php

/**
 * API-11: one customer cancel rule (`Order::isCustomerCancellable()` = `created` or `printing`)
 * for `cancel`, sidebar `confirm-cancel` and `can_cancel` (show + list).
 * D2: cancelling an order the workshop already has (`ai_dispatched_at`) tells the machine
 * (queued `NotifyWorkshopOrderCancelJob`) and raises a `system_alerts` row.
 */

use App\Jobs\Order\NotifyWorkshopOrderCancelJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function cancelRuleCustomer(): User
{
    return User::query()->create([
        'name' => 'Cancel Rule Customer',
        'username' => 'cancel-rule-'.fake()->unique()->numerify('####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0915000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function cancelRuleOrder(User $owner, string $status, bool $dispatched = true): Order
{
    return Order::query()->forceCreate([
        'code' => 'CR'.fake()->unique()->numerify('######'),
        'user_id' => $owner->id,
        'status' => $status,
        'total_amount' => 100000,
        'shop_name' => 'Shop Huy',
        'ai_dispatched_at' => $dispatched ? now() : null,
    ]);
}

it('refuses a printed order on both cancel endpoints', function (string $endpoint) {
    Bus::fake([NotifyWorkshopOrderCancelJob::class]);
    Http::fake();
    $user = cancelRuleCustomer();
    Sanctum::actingAs($user);
    $order = cancelRuleOrder($user, Order::STATUS_PRINTED);

    $this->postJson("/api/v1/user/orders/{$order->id}/{$endpoint}", ['cancel_reason' => 'Đổi ý'])
        ->assertOk()
        ->assertJsonPath('status', false);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTED);
    Http::assertNothingSent();
    Bus::assertNotDispatched(NotifyWorkshopOrderCancelJob::class);
})->with(['cancel', 'confirm-cancel']);

it('accepts a printing order on both cancel endpoints', function (string $endpoint) {
    Bus::fake([NotifyWorkshopOrderCancelJob::class]);
    Http::fake(['*/api/order-cancel-notice' => Http::response(['cancelled' => true])]);
    $user = cancelRuleCustomer();
    Sanctum::actingAs($user);
    $order = cancelRuleOrder($user, Order::STATUS_PRINTING);

    $this->postJson("/api/v1/user/orders/{$order->id}/{$endpoint}", ['cancel_reason' => 'Đổi ý'])
        ->assertOk()
        ->assertJsonPath('status', true);

    expect($order->fresh()->status)->toBe(Order::STATUS_CANCELLED);
})->with(['cancel', 'confirm-cancel']);

it('exposes can_cancel in show and list', function () {
    $user = cancelRuleCustomer();
    Sanctum::actingAs($user);
    $printing = cancelRuleOrder($user, Order::STATUS_PRINTING);
    $printed = cancelRuleOrder($user, Order::STATUS_PRINTED);

    $this->getJson("/api/v1/user/orders/{$printing->id}")->assertJsonPath('result.can_cancel', true);
    $this->getJson("/api/v1/user/orders/{$printed->id}")->assertJsonPath('result.can_cancel', false);

    $list = collect($this->getJson('/api/v1/user/orders')->assertOk()->json('data'))->keyBy('id');
    expect($list[$printing->id]['can_cancel'])->toBeTrue()
        ->and($list[$printed->id]['can_cancel'])->toBeFalse();
});

it('tells the workshop and alerts staff only when the order was dispatched', function (bool $dispatched) {
    Bus::fake([NotifyWorkshopOrderCancelJob::class]);
    $user = cancelRuleCustomer();
    Sanctum::actingAs($user);
    $order = cancelRuleOrder($user, Order::STATUS_CREATED, $dispatched);

    $this->postJson("/api/v1/user/orders/{$order->id}/cancel", ['cancel_reason' => 'Đổi ý'])
        ->assertOk()
        ->assertJsonPath('status', true);

    $alerts = DB::table('system_alerts')->where('order_code', $order->code)->where('source', 'ORDER_CANCEL');
    if ($dispatched) {
        expect($alerts->count())->toBe(1)
            ->and($alerts->value('title'))->toContain($order->code);
        Bus::assertDispatched(NotifyWorkshopOrderCancelJob::class, fn ($job) => $job->orderId === $order->id && $job->customerName === 'Shop Huy');
    } else {
        expect($alerts->count())->toBe(0);
        Bus::assertNotDispatched(NotifyWorkshopOrderCancelJob::class);
    }
})->with(['dispatched' => true, 'not dispatched' => false]);

it('job posts confirm_cancel to the workshop machine', function () {
    Http::fake(['*/api/order-cancel-notice' => Http::response(['cancelled' => true])]);
    config(['services.workshop.url' => 'http://workshop.test']);
    $order = cancelRuleOrder(cancelRuleCustomer(), Order::STATUS_CANCELLED);

    (new NotifyWorkshopOrderCancelJob($order->id, 'Shop Huy'))->handle();

    Http::assertSent(fn (Request $request) => $request->url() === 'http://workshop.test/api/order-cancel-notice'
        && $request['order_code'] === $order->code
        && $request['customer_name'] === 'Shop Huy'
        && $request['mode'] === 'confirm_cancel');
});

it('job throws on a machine error so the queue retries', function () {
    Http::fake(['*' => Http::response('down', 500)]);
    $order = cancelRuleOrder(cancelRuleCustomer(), Order::STATUS_CANCELLED);

    (new NotifyWorkshopOrderCancelJob($order->id, 'Shop Huy'))->handle();
})->throws(RuntimeException::class);

it('job is off when WORKSHOP_URL is empty or the order was restored', function (string $url, string $status) {
    Http::fake();
    config(['services.workshop.url' => $url]);
    $order = cancelRuleOrder(cancelRuleCustomer(), $status);

    (new NotifyWorkshopOrderCancelJob($order->id, 'Shop Huy'))->handle();

    Http::assertNothingSent();
})->with([
    'empty url' => ['', Order::STATUS_CANCELLED],
    'restored' => ['http://workshop.test', Order::STATUS_PRINTING],
]);

function cancelRulePrintConfirmedItem(Order $order, User $by): void
{
    OrderItem::query()->create([
        'order_id' => $order->id, 'product_code' => 'SKU-CR', 'product_name' => 'Ảnh in',
        'width_cm' => 20, 'height_cm' => 30, 'base_price' => 100000, 'quantity' => 1,
        'included_quantity' => 1, 'uploaded_quantity' => 1, 'extra_quantity' => 0, 'extra_image_price' => 0,
        'line_total' => 100000, 'status' => Order::STATUS_PRINTING, 'has_stand' => false, 'stand_price' => 0,
        'box_price' => 0, 'images' => [],
        'print_confirmed_by' => $by->id, 'print_confirmed_at' => now(),
    ]);
}

it('refuses a printing order with a print-confirmed item everywhere (one rule)', function (string $endpoint) {
    Bus::fake([NotifyWorkshopOrderCancelJob::class]);
    Http::fake(['*/api/order-cancel-notice' => Http::response(['cancelled' => true])]);
    $user = cancelRuleCustomer();
    Sanctum::actingAs($user);
    $order = cancelRuleOrder($user, Order::STATUS_PRINTING);
    cancelRulePrintConfirmedItem($order, $user);

    $this->postJson("/api/v1/user/orders/{$order->id}/{$endpoint}", ['cancel_reason' => 'Đổi ý'])
        ->assertOk()
        ->assertJsonPath('status', false);
    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTING);

    $this->getJson("/api/v1/user/orders/{$order->id}")->assertJsonPath('result.can_cancel', false);
    $row = collect($this->getJson('/api/v1/user/orders')->json('data'))->firstWhere('id', $order->id);
    expect($row['can_cancel'])->toBeFalse();
})->with(['cancel', 'confirm-cancel']);

it('reads the item check from withExists without a query per order', function () {
    $user = cancelRuleCustomer();
    $blocked = cancelRuleOrder($user, Order::STATUS_PRINTING);
    cancelRulePrintConfirmedItem($blocked, $user);
    cancelRuleOrder($user, Order::STATUS_PRINTING);

    $orders = Order::query()
        ->withExists(['items as has_item_in_ghep_khung' => fn ($q) => $q->where(fn ($w) => Order::whereItemInGhepKhung($w))])
        ->orderBy('id')->get();

    DB::enableQueryLog();
    $answers = $orders->map->isCustomerCancellable()->all();
    expect($answers)->toBe([false, true])->and(DB::getQueryLog())->toBe([]);
});

it('sidebar confirm-cancel refuses a produced order', function () {
    Http::fake(['*/api/order-cancel-notice' => Http::response(['cancelled' => true])]);
    $user = cancelRuleCustomer();
    Sanctum::actingAs($user);
    $order = cancelRuleOrder($user, Order::STATUS_PRODUCED);

    $this->postJson("/api/v1/user/orders/{$order->id}/confirm-cancel")
        ->assertOk()
        ->assertJsonPath('status', false);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);
});

it('job raises a second alert when the machine already laid the order out', function (array $machine, int $alerts) {
    Http::fake(['*/api/order-cancel-notice' => Http::response($machine)]);
    config(['services.workshop.url' => 'http://workshop.test']);
    $order = cancelRuleOrder(cancelRuleCustomer(), Order::STATUS_CANCELLED);

    (new NotifyWorkshopOrderCancelJob($order->id, 'Shop Huy'))->handle();

    $rows = DB::table('system_alerts')->where('order_code', $order->code)->where('source', 'ORDER_CANCEL')->where('severity', 'critical');
    expect($rows->count())->toBe($alerts);
    if ($alerts) {
        expect($rows->value('title'))->toContain($order->code);
    }
})->with([
    'in ghép khung, not cancelled' => [['in_ghep_khung' => true, 'cancelled' => false], 1],
    'cancelled on the machine' => [['in_ghep_khung' => true, 'cancelled' => true], 0],
    'not in ghép khung' => [['cancelled' => true], 0],
]);

it('hides can_cancel from a viewer who cannot cancel: the owner looking at a team member order', function () {
    $owner = cancelRuleCustomer();
    $member = cancelRuleCustomer();
    $member->forceFill(['parent_user_id' => $owner->id])->save();
    $order = cancelRuleOrder($member, Order::STATUS_CREATED, dispatched: false);
    $staff = cancelRuleCustomer();
    $staff->forceFill(['is_staff' => User::IS_STAFF])->save();

    foreach ([[$owner, false], [$member, true], [$staff, true]] as [$viewer, $expected]) {
        Sanctum::actingAs($viewer->fresh());
        $this->getJson("/api/v1/user/orders/{$order->id}")->assertOk()->assertJsonPath('result.can_cancel', $expected);
        $this->getJson('/api/v1/user/orders')->assertOk()->assertJsonPath('data.0.can_cancel', $expected);
    }
});
