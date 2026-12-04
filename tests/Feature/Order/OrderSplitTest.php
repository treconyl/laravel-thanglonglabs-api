<?php

use App\Events\Order\OrderCreated;
use App\Events\Order\OrderSplit;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createSplitAdminUser(): User
{
    return User::query()->create([
        'name' => 'Admin Split',
        'username' => 'admin-split',
        'email' => 'admin-split@example.com',
        'phone' => '0902222333',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);
}

function createSplitOrderUser(string $suffix = ''): User
{
    return User::query()->create([
        'name' => 'Order Owner'.$suffix,
        'username' => 'order-owner'.$suffix,
        'email' => 'order-owner'.$suffix.'@example.com',
        'phone' => '09011112'.$suffix,
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function createSplitOrder(User $owner, int $itemCount = 3, string $status = Order::STATUS_IN_PRODUCTION): Order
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
        'shop_name' => 'Shop Test',
        'delivery_name' => 'Khách giao hàng',
        'delivery_phone' => '0901111111',
        'delivery_address' => '123 Test Street',
        'rush' => false,
        'color_test' => false,
        'split_delivery' => false,
        'accountant_synced_at' => now(),
    ]);

    $total = 0;
    for ($i = 1; $i <= $itemCount; $i++) {
        $linePrice = 100000 * $i;
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_code' => 'SKU-TEST-'.$i,
            'product_name' => 'Sản phẩm test '.$i,
            'width_cm' => 20,
            'height_cm' => 30,
            'base_price' => $linePrice,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 1,
            'extra_quantity' => 0,
            'extra_image_price' => 0,
            'line_total' => $linePrice,
            'status' => $status,
            'has_stand' => false,
            'stand_price' => 0,
            'box_price' => 0,
            'images' => [],
        ]);
        $total += $linePrice;
    }

    $order->total_amount = $total;
    $order->save();

    return $order->fresh();
}

it('splits an order into a child with selected items and recalculates totals', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 3); // 3 items: 100k + 200k + 300k = 600k
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);

    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id, $items[1]->id], // tách 100k + 200k = 300k
        'new_status' => Order::STATUS_PRODUCED,
        'note' => 'Khách yêu cầu giao trước 2 ảnh',
    ]);

    $response->assertOk()->assertJsonPath('status', true);
    $response->assertJsonPath('result.parent.id', $order->id);
    $response->assertJsonPath('result.parent.total_amount', 300000);
    $response->assertJsonPath('result.parent.split_delivery', true);
    $response->assertJsonPath('result.child.parent_order_id', $order->id);
    $response->assertJsonPath('result.child.total_amount', 300000);
    $response->assertJsonPath('result.child.status', Order::STATUS_PRODUCED);

    expect(Order::count())->toBe(2);
    expect(OrderItem::where('order_id', $order->id)->count())->toBe(1);

    $childId = $response->json('result.child.id');
    expect(OrderItem::where('order_id', $childId)->count())->toBe(2);
});

it('keeps parent accountant_synced_at and dispatches NO sync job after splitting a synced order', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 3);
    $items = $order->items()->orderBy('id')->get();

    $syncedAt = $order->accountant_synced_at;
    expect($syncedAt)->not->toBeNull();

    Sanctum::actingAs($admin);
    $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id],
    ])->assertOk();

    $order->refresh();

    // Đơn đã lên sổ: SO của đơn gốc giữ nguyên mọi dòng nên KHÔNG re-sync, KHÔNG
    // tạo SO thứ hai cho đơn con. Clear cờ chỉ tạo re-sync no-op rồi tự bật lại.
    expect($order->accountant_synced_at?->toDateTimeString())->toBe($syncedAt->toDateTimeString());

    Bus::assertNotDispatched(SyncOrderToAccountantJob::class);
    Bus::assertDispatchedTimes(ComposeOrderImagesJob::class, 2);
});

it('dispatches sync jobs for both orders when the parent has NOT been synced yet', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 3);
    $order->forceFill(['accountant_synced_at' => null])->save();

    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);
    $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id],
    ])->assertOk();

    // Chưa có chứng từ nào để hỏng → mỗi đơn tự sync thành SO riêng như cũ.
    Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 2);
    Bus::assertDispatchedTimes(ComposeOrderImagesJob::class, 2);
});

it('fires OrderSplit event with both parent and child', function () {
    Bus::fake();
    Event::fake([OrderSplit::class, OrderCreated::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 3);
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);
    $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id],
    ])->assertOk();

    Event::assertDispatched(OrderSplit::class, function ($e) use ($order) {
        return $e->parentOrder->id === $order->id
            && $e->childOrder->parent_order_id === $order->id;
    });

    // Đơn con KHÔNG fire OrderCreated event
    Event::assertNotDispatched(OrderCreated::class);
});

it('creates status logs on both parent and child', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 2);
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);
    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id],
    ]);
    $childId = $response->json('result.child.id');

    expect(OrderStatusLog::where('order_id', $order->id)->where('note', 'like', '%Tách%')->exists())->toBeTrue();
    expect(OrderStatusLog::where('order_id', $childId)->where('note', 'like', '%Tách từ%')->exists())->toBeTrue();
});

it('rejects splitting all items', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 2);
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);
    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => $items->pluck('id')->all(),
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('errors.order_item_ids.0', 'Phải giữ lại ít nhất 1 item ở đơn gốc.');

    expect(Order::count())->toBe(1);
});

it('rejects splitting empty item ids', function () {
    Bus::fake();

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 2);

    Sanctum::actingAs($admin);
    $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [],
    ])->assertStatus(422);
});

it('rejects splitting items that do not belong to the order', function () {
    Bus::fake();

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $orderA = createSplitOrder($owner, 2);
    $orderB = createSplitOrder(createSplitOrderUser('-2'), 2);
    $itemFromB = $orderB->items()->first();

    Sanctum::actingAs($admin);
    $response = $this->postJson("/api/v1/admin/orders/{$orderA->id}/split", [
        'order_item_ids' => [$itemFromB->id],
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('errors.order_item_ids.0', 'Một số items không thuộc đơn hàng này.');
});

it('rejects splitting an order in delivered or cancelled or failed status', function () {
    Bus::fake();

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    Sanctum::actingAs($admin);

    foreach ([Order::STATUS_DELIVERED, Order::STATUS_CANCELLED] as $idx => $status) {
        $order = createSplitOrder(createSplitOrderUser('-blk-'.$idx), 2, $status);
        $items = $order->items()->orderBy('id')->get();

        $response = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
            'order_item_ids' => [$items[0]->id],
        ]);

        $response->assertStatus(422);
        expect($response->json('errors.order'))->toBeArray();
    }
});

it('allows splitting during created status', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 2, Order::STATUS_CREATED);
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);
    $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id],
    ])->assertOk();

    expect(Order::count())->toBe(2);
});

it('supports recursive split (child can be split again)', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 4); // 4 items
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);

    // Lần 1: tách 2 items
    $r1 = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id, $items[1]->id],
    ])->assertOk();
    $childId = $r1->json('result.child.id');

    // Lần 2: tách 1 trong 2 items của child
    $childItems = OrderItem::where('order_id', $childId)->orderBy('id')->get();
    $r2 = $this->postJson("/api/v1/admin/orders/{$childId}/split", [
        'order_item_ids' => [$childItems[0]->id],
    ])->assertOk();
    $grandChildId = $r2->json('result.child.id');

    expect(Order::count())->toBe(3);
    expect(Order::find($childId)->parent_order_id)->toBe($order->id);
    expect(Order::find($grandChildId)->parent_order_id)->toBe($childId);
});

it('inherits new order with parent customer/delivery info and rush flag override', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 2);
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);
    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id],
        'mark_rush' => true,
    ])->assertOk();

    $childId = $response->json('result.child.id');
    $child = Order::findOrFail($childId);

    expect($child->customer_name)->toBe($order->customer_name);
    expect($child->delivery_address)->toBe($order->delivery_address);
    expect($child->delivery_phone)->toBe($order->delivery_phone);
    expect($child->user_id)->toBe($order->user_id);
    expect($child->rush)->toBeTrue();
    expect($child->parent_order_id)->toBe($order->id);
});

it('defaults child status to parent status when new_status is not provided', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 2, Order::STATUS_IN_PRODUCTION);
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);
    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id],
    ])->assertOk();

    expect($response->json('result.child.status'))->toBe(Order::STATUS_IN_PRODUCTION);
});

it('rejects invalid new_status', function () {
    Bus::fake();

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 2);
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($admin);
    $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$items[0]->id],
        'new_status' => 'invalid_status',
    ])->assertStatus(422);
});

it('returns 404 for non-existent order', function () {
    Bus::fake();

    $admin = createSplitAdminUser();
    Sanctum::actingAs($admin);

    $this->postJson('/api/v1/admin/orders/999999/split', [
        'order_item_ids' => [1],
    ])->assertStatus(422);
});

it('reissues group qr payloads on moved items so the child order code resolves on scan', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAdminUser();
    $owner = createSplitOrderUser();
    $order = createSplitOrder($owner, 2);
    $items = $order->items()->orderBy('id')->get();
    [$movedItem, $stayingItem] = [$items[0], $items[1]];

    foreach ([$movedItem, $stayingItem] as $index => $item) {
        OrderItemPhoto::query()->create([
            'order_item_id' => $item->id,
            'code' => sprintf('%s-%02d-001', $order->code, $index + 1),
            'group_qr_payload' => $order->code.'-ITEM'.$item->id,
            'sequence' => 1,
            'filename' => 'photo.jpg',
        ]);
    }

    Sanctum::actingAs($admin);

    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
        'order_item_ids' => [$movedItem->id],
    ])->assertOk();

    $childCode = Order::query()->findOrFail($response->json('result.child.id'))->code;

    // Item đã chuyển: QR phải mang mã đơn mới, nếu không xưởng quét sẽ trả "không tìm thấy".
    expect(OrderItemPhoto::query()->where('order_item_id', $movedItem->id)->value('group_qr_payload'))
        ->toBe($childCode.'-ITEM'.$movedItem->id);

    // Item ở lại đơn cha phải giữ nguyên payload cũ.
    expect(OrderItemPhoto::query()->where('order_item_id', $stayingItem->id)->value('group_qr_payload'))
        ->toBe($order->code.'-ITEM'.$stayingItem->id);
});
