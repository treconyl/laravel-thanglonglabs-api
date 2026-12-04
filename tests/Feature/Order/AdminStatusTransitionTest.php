<?php

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Models\Order;
use App\Models\OrderDeliveryProof;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Admin-side transitions (docs/handover/order-flow-mismatches.md API-05/06/07/08/09/14/24):
 * forward moves walk the sequence, anything that rewrites history needs an admin `force`.
 */
beforeEach(function () {
    Http::fake();
    Storage::fake('public');
    Bus::fake([ComposeOrderImagesJob::class]);
});

function astUser(string $isStaff = User::IS_STAFF, ?string $roleName = null): User
{
    $user = User::query()->create([
        'name' => 'U '.fake()->unique()->numerify('####'),
        'username' => 'ast-'.fake()->unique()->numerify('######'),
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

/**
 * @param  array<string, mixed>  $attributes
 * @param  array<int, array<string, mixed>>  $items
 */
function astOrder(string $status, array $attributes = [], array $items = [[]]): Order
{
    $order = Order::forceCreate([
        'user_id' => astUser(User::IS_USER)->id,
        'code' => 'AST'.fake()->unique()->numerify('######'),
        'status' => $status,
        'total_amount' => 100000,
        'ai_dispatched_at' => now(),
        ...$attributes,
    ]);

    foreach ($items as $i => $item) {
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_code' => 'SKU-AST-'.$i,
            'product_name' => 'Item '.$i,
            'width_cm' => 20,
            'height_cm' => 30,
            'base_price' => 50000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 1,
            'extra_quantity' => 0,
            'extra_image_price' => 0,
            'line_total' => 50000,
            'status' => OrderItem::STATUS_IN_PRODUCTION,
            'has_stand' => false,
            'stand_price' => 0,
            'box_price' => 0,
            'images' => [],
            ...$item,
        ]);
    }

    return $order->fresh();
}

// ── API-08: backward moves / late cancel need an admin `force` ──────────────

it('refuses a backward drag without force and leaves the order alone', function () {
    $order = astOrder(Order::STATUS_PRODUCED);
    Sanctum::actingAs(astUser(roleName: User::ROLE_ADMIN));

    $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => Order::STATUS_PRINTING])
        ->assertOk()
        ->assertJsonPath('status', false);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);
});

it('refuses cancelling a delivered order without force, allows cancelling before produced', function () {
    $delivered = astOrder(Order::STATUS_DELIVERED);
    $printing = astOrder(Order::STATUS_PRINTING);
    Sanctum::actingAs(astUser());

    $this->postJson("/api/v1/admin/orders/{$delivered->id}/status", ['status' => Order::STATUS_CANCELLED])
        ->assertJsonPath('status', false);
    $this->postJson("/api/v1/admin/orders/{$printing->id}/status", ['status' => Order::STATUS_CANCELLED])
        ->assertJsonPath('status', true);

    expect($delivered->fresh()->status)->toBe(Order::STATUS_DELIVERED)
        ->and($printing->fresh()->status)->toBe(Order::STATUS_CANCELLED);
});

it('rejects force from a staff account that is not admin (403)', function () {
    $order = astOrder(Order::STATUS_DELIVERED);
    Sanctum::actingAs(astUser(roleName: User::ROLE_MODERATOR));

    $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => Order::STATUS_CANCELLED, 'force' => true])
        ->assertForbidden()
        ->assertJsonPath('status', false);

    expect($order->fresh()->status)->toBe(Order::STATUS_DELIVERED);
});

it('lets an admin force a late cancel and flags the stale SO/HD in the log', function () {
    $order = astOrder(Order::STATUS_DELIVERED, [
        'accountant_synced_at' => now(),
        'accountant_invoiced_at' => now(),
    ]);
    Sanctum::actingAs(astUser(roleName: User::ROLE_SUPER_ADMIN));

    $this->postJson("/api/v1/admin/orders/{$order->id}/status", [
        'status' => Order::STATUS_CANCELLED,
        'force' => true,
        'cancel_reason' => 'Khách trả hàng',
    ])->assertOk()->assertJsonPath('status', true);

    $log = OrderStatusLog::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
    expect($order->fresh()->status)->toBe(Order::STATUS_CANCELLED)
        ->and($log->status)->toBe(Order::STATUS_CANCELLED)
        ->and($log->note)->toContain('[Kế toán]');
});

it('re-composes on a move back to created only through the forced admin path', function () {
    $order = astOrder(Order::STATUS_PRINTING);
    Sanctum::actingAs(astUser(roleName: User::ROLE_ADMIN));

    $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => Order::STATUS_CREATED])
        ->assertJsonPath('status', false);
    Bus::assertNotDispatched(ComposeOrderImagesJob::class);

    $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => Order::STATUS_CREATED, 'force' => true])
        ->assertJsonPath('status', true);
    Bus::assertDispatched(ComposeOrderImagesJob::class);
    expect($order->fresh()->status)->toBe(Order::STATUS_CREATED);
});

// ── API-09: shippers only reach the delivery routes ──────────────────────────

it('forbids a shipper from setStatus, next-status and other admin writes', function () {
    $shipper = astUser(roleName: User::ROLE_SHIPPER);
    $order = astOrder(Order::STATUS_DELIVERING, ['delivery_user_id' => $shipper->id]);
    Sanctum::actingAs($shipper);

    $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => Order::STATUS_CREATED, 'force' => true])->assertForbidden();
    $this->postJson("/api/v1/admin/orders/{$order->id}/next-status")->assertForbidden();
    $this->postJson("/api/v1/admin/orders/{$order->id}/resume-to-printing")->assertForbidden();
    $this->getJson('/api/v1/admin/supply-orders')->assertForbidden();

    expect($order->fresh()->status)->toBe(Order::STATUS_DELIVERING);
});

it('still lets a shipper confirm his own delivery with a photo', function () {
    $shipper = astUser(roleName: User::ROLE_SHIPPER);
    $order = astOrder(Order::STATUS_DELIVERING, ['delivery_user_id' => $shipper->id]);
    Sanctum::actingAs($shipper);

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof", ['url' => '/storage/p.jpg'])
        ->assertOk()
        ->assertJsonPath('result.status', Order::STATUS_DELIVERED);
});

// ── API-06 / API-03: delivery proof only delivers a deliverable order ────────

it('stores the proof but does not deliver a cancelled order', function () {
    $order = astOrder(Order::STATUS_CANCELLED);
    Sanctum::actingAs(astUser());

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof", ['url' => '/storage/p.jpg', 'mark_delivered' => true])
        ->assertOk()
        ->assertJsonPath('result.status', Order::STATUS_CANCELLED);

    expect($order->fresh()->status)->toBe(Order::STATUS_CANCELLED)
        ->and(OrderDeliveryProof::query()->where('order_id', $order->id)->count())->toBe(1);
});

it('delivers a produced order through ConfirmDeliveryService (delivered_at, items done)', function () {
    $order = astOrder(Order::STATUS_PRODUCED);
    Sanctum::actingAs(astUser());

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof", ['url' => '/storage/p.jpg', 'mark_delivered' => true])
        ->assertOk()
        ->assertJsonPath('result.status', Order::STATUS_DELIVERED);

    $fresh = $order->fresh(['items']);
    expect($fresh->delivered_at)->not->toBeNull()
        ->and($fresh->items->every(fn (OrderItem $item) => $item->status === OrderItem::STATUS_PRODUCED))->toBeTrue()
        ->and(OrderDeliveryProof::query()->where('order_id', $order->id)->count())->toBe(1);
});

it('does not deliver an order still waiting for payment', function () {
    $order = astOrder(Order::STATUS_DELIVERING, [
        'payment_required_before_production' => true,
        'payment_confirmed' => false,
    ]);
    Sanctum::actingAs(astUser());

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof", ['url' => '/storage/p.jpg'])
        ->assertStatus(422)
        ->assertJsonPath('message', Order::PAYMENT_HOLD_MESSAGE);

    expect($order->fresh()->status)->toBe(Order::STATUS_DELIVERING);
});

// ── API-07: "next step" side effects ─────────────────────────────────────────

it('sets delivered_at when next-status delivers', function () {
    $order = astOrder(Order::STATUS_DELIVERING);
    Sanctum::actingAs(astUser());

    $this->postJson("/api/v1/admin/orders/{$order->id}/next-status")->assertJsonPath('status', true);

    expect($order->fresh()->status)->toBe(Order::STATUS_DELIVERED)
        ->and($order->fresh()->delivered_at)->not->toBeNull();
});

it('refuses a manual created -> printing before image processing was dispatched', function (string $route) {
    $order = astOrder(Order::STATUS_CREATED, ['ai_dispatched_at' => null]);
    Sanctum::actingAs(astUser());

    $payload = $route === 'status' ? ['status' => Order::STATUS_PRINTING] : [];
    $this->postJson("/api/v1/admin/orders/{$order->id}/{$route}", $payload)->assertJsonPath('status', false);

    expect($order->fresh()->status)->toBe(Order::STATUS_CREATED);
})->with(['next-status', 'status']);

// ── API-05: one "produced" rule (every item CNC-confirmed or produced) ───────

it('moves to produced when every item is CNC-confirmed, print confirmation not required', function (string $route) {
    $staff = astUser();
    $order = astOrder(Order::STATUS_IN_PRODUCTION, [], [
        ['cnc_confirmed_by' => $staff->id, 'cnc_confirmed_at' => now()],
        ['status' => OrderItem::STATUS_PRODUCED],
    ]);
    Sanctum::actingAs($staff);

    $url = match ($route) {
        'next-status' => "/api/v1/admin/orders/{$order->id}/next-status",
        'status' => "/api/v1/admin/orders/{$order->id}/status",
        'produced' => "/api/v1/user/orders/{$order->id}/produced",
    };
    $this->postJson($url, ['status' => Order::STATUS_PRODUCED])->assertJsonPath('status', true);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRODUCED);
})->with(['next-status', 'status', 'produced']);

// ── API-14: split child walks forward from the parent's step ────────────────

it('rejects splitting into delivered or cancelled', function (string $target) {
    $order = astOrder(Order::STATUS_PRODUCED, [], [[], []]);
    Sanctum::actingAs(astUser());

    $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$order->items()->value('id')],
        'new_status' => $target,
    ])->assertStatus(422);
})->with([Order::STATUS_DELIVERED, Order::STATUS_CANCELLED]);

it('walks the split child step by step and caps its item statuses at produced', function () {
    $order = astOrder(Order::STATUS_IN_PRODUCTION, [], [[], []]);
    Sanctum::actingAs(astUser());

    $childId = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$order->items()->value('id')],
        'new_status' => Order::STATUS_DELIVERING,
    ])->assertOk()->assertJsonPath('status', true)->json('result.child.id');

    $child = Order::query()->with('items')->findOrFail($childId);
    $logged = OrderStatusLog::query()->where('order_id', $childId)->orderBy('id')->pluck('status')->all();

    expect($child->status)->toBe(Order::STATUS_DELIVERING)
        ->and($child->items->pluck('status')->unique()->all())->toBe([OrderItem::STATUS_PRODUCED])
        ->and($logged)->toBe([Order::STATUS_IN_PRODUCTION, Order::STATUS_PRODUCED, Order::STATUS_DELIVERING]);
});

// ── API-24: hard delete only before production and before the accountant ────

it('deletes only created/cancelled orders that never reached the accountant', function (string $status, bool $synced, bool $deleted) {
    $order = astOrder($status, ['accountant_synced_at' => $synced ? now() : null]);
    Sanctum::actingAs(astUser());

    $this->deleteJson("/api/v1/admin/orders/{$order->id}")->assertStatus($deleted ? 200 : 422);

    expect(Order::query()->whereKey($order->id)->exists())->toBe(! $deleted);
})->with([
    'created' => [Order::STATUS_CREATED, false, true],
    'cancelled' => [Order::STATUS_CANCELLED, false, true],
    'printing' => [Order::STATUS_PRINTING, false, false],
    'delivered' => [Order::STATUS_DELIVERED, false, false],
    'cancelled but synced' => [Order::STATUS_CANCELLED, true, false],
]);
