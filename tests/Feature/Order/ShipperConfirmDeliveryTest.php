<?php

use App\Events\Order\OrderStatusChanged;
use App\Models\Address;
use App\Models\Order;
use App\Models\OrderDeliveryProof;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Luồng giao hàng chốt 22/10/2026: Quầy quét mã → `delivering` (+ gán shipper, không bắt
 * buộc) → shipper bấm nút đỏ "Xác nhận giao" (ảnh tuỳ chọn) → `delivered`. Không có ảnh
 * thì nhà xe trong hồ sơ khách được chốt vào `orders.delivery_carrier`.
 */
beforeEach(function () {
    Http::fake();
    Storage::fake('public');
});

function confirmDeliveryUser(string $isStaff = User::IS_USER, ?string $roleName = null): User
{
    $user = User::query()->create([
        'name' => 'U '.fake()->unique()->numerify('####'),
        'username' => 'cd-'.fake()->unique()->numerify('######'),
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

function confirmDeliveryOrder(string $status, ?int $deliveryUserId = null, array $attributes = []): Order
{
    return Order::forceCreate([
        'user_id' => $attributes['user_id'] ?? confirmDeliveryUser()->id,
        'code' => 'CD'.fake()->unique()->numerify('######'),
        'status' => $status,
        'total_amount' => 100000,
        'delivery_user_id' => $deliveryUserId,
        ...$attributes,
    ]);
}

it('shipper xác nhận giao có ảnh: đơn sang Đã giao, lưu ảnh, đi qua Đang giao', function () {
    Event::fake([OrderStatusChanged::class]);
    $shipper = confirmDeliveryUser(User::IS_STAFF, 'Shipper');
    $order = confirmDeliveryOrder(Order::STATUS_PRODUCED, $shipper->id);

    Sanctum::actingAs($shipper);

    $this->post("/api/v1/admin/orders/{$order->id}/delivery-proof/confirm", [
        'image' => UploadedFile::fake()->image('giao.jpg'),
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.status', Order::STATUS_DELIVERED);

    $order->refresh();
    expect($order->status)->toBe(Order::STATUS_DELIVERED)
        ->and($order->delivered_at)->not->toBeNull()
        ->and(OrderDeliveryProof::where('order_id', $order->id)->count())->toBe(1);

    $logged = $order->statusLogs()->pluck('status')->all();
    expect($logged)->toContain(Order::STATUS_DELIVERING)->toContain(Order::STATUS_DELIVERED);

    Event::assertDispatched(OrderStatusChanged::class, fn ($e) => $e->newStatus === Order::STATUS_DELIVERING);
    Event::assertDispatched(OrderStatusChanged::class, fn ($e) => $e->newStatus === Order::STATUS_DELIVERED);
});

it('nhận ảnh dạng URL đã tải qua /upload (cách admin web gửi)', function () {
    $shipper = confirmDeliveryUser(User::IS_STAFF, 'Shipper');
    $order = confirmDeliveryOrder(Order::STATUS_DELIVERING, $shipper->id);

    Sanctum::actingAs($shipper);

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof/confirm", [
        'url' => '/storage/delivery_proofs/x.jpg',
    ])->assertOk();

    expect(OrderDeliveryProof::where('order_id', $order->id)->value('url'))->toBe('/storage/delivery_proofs/x.jpg');
});

it('không có ảnh thì chốt nhà xe trong hồ sơ khách (của chủ shop)', function () {
    $shipper = confirmDeliveryUser(User::IS_STAFF, 'Shipper');
    $owner = confirmDeliveryUser();
    $sub = confirmDeliveryUser();
    $sub->forceFill(['parent_user_id' => $owner->id])->save();
    Address::query()->create([
        'user_id' => $owner->id,
        'name' => 'Nhà xe',
        'phone' => '0283838383',
        'address_type' => 'carrier',
        'address_line' => 'Phương Trang 51B-123.45',
    ]);
    $order = confirmDeliveryOrder(Order::STATUS_DELIVERING, $shipper->id, ['user_id' => $sub->id]);

    Sanctum::actingAs($shipper);

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof/confirm")
        ->assertOk()
        ->assertJsonPath('result.delivery_carrier', 'Phương Trang 51B-123.45');

    $order->refresh();
    expect($order->status)->toBe(Order::STATUS_DELIVERED)
        ->and($order->delivery_carrier)->toBe('Phương Trang 51B-123.45')
        ->and(OrderDeliveryProof::where('order_id', $order->id)->count())->toBe(0);
});

it('không lấy delivery_address của đơn làm nhà xe (đơn web lưu địa chỉ nhà khách ở đó)', function () {
    $shipper = confirmDeliveryUser(User::IS_STAFF, 'Shipper');
    $order = confirmDeliveryOrder(Order::STATUS_DELIVERING, $shipper->id, [
        'delivery_address' => '12 Lê Lợi, P. Bến Thành, Q1',
    ]);

    Sanctum::actingAs($shipper);

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof/confirm")->assertOk();

    expect($order->refresh()->delivery_carrier)->toBeNull();
});

it('shipper không chốt được đơn giao cho người khác', function () {
    $shipper = confirmDeliveryUser(User::IS_STAFF, 'Shipper');
    $other = confirmDeliveryUser(User::IS_STAFF, 'Shipper');
    $order = confirmDeliveryOrder(Order::STATUS_DELIVERING, $other->id);

    Sanctum::actingAs($shipper);

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof/confirm")->assertForbidden();
    expect($order->refresh()->status)->toBe(Order::STATUS_DELIVERING);
});

it('đơn chưa tới khâu giao thì không xác nhận giao được', function () {
    $shipper = confirmDeliveryUser(User::IS_STAFF, 'Shipper');
    $order = confirmDeliveryOrder(Order::STATUS_PRINTING, $shipper->id);

    Sanctum::actingAs($shipper);

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof/confirm")->assertStatus(422);
    expect($order->refresh()->status)->toBe(Order::STATUS_PRINTING);
});

it('Quầy chốt được đơn khách tự đến lấy (không gán shipper)', function () {
    $quay = confirmDeliveryUser(User::IS_STAFF, 'Quầy');
    $order = confirmDeliveryOrder(Order::STATUS_DELIVERING, $quay->id);

    Sanctum::actingAs($quay);

    $this->postJson("/api/v1/admin/orders/{$order->id}/delivery-proof/confirm")->assertOk();
    expect($order->refresh()->status)->toBe(Order::STATUS_DELIVERED);
});

it('gán / bỏ gán shipper chỉ đổi người giao, không đổi trạng thái hay bắn sự kiện kế toán', function () {
    Event::fake([OrderStatusChanged::class]);
    $quay = confirmDeliveryUser(User::IS_STAFF, 'Quầy');
    $shipper = confirmDeliveryUser(User::IS_STAFF, 'Shipper');
    $order = confirmDeliveryOrder(Order::STATUS_DELIVERING, $quay->id);

    Sanctum::actingAs($quay);

    $this->postJson("/api/v1/admin/orders/{$order->id}/assign-shipper", ['delivery_user_id' => $shipper->id])->assertOk();
    expect($order->refresh()->delivery_user_id)->toBe($shipper->id)
        ->and($order->status)->toBe(Order::STATUS_DELIVERING);

    $this->postJson("/api/v1/admin/orders/{$order->id}/assign-shipper", ['delivery_user_id' => null])->assertOk();
    expect($order->refresh()->delivery_user_id)->toBeNull()
        ->and($order->status)->toBe(Order::STATUS_DELIVERING);

    Event::assertNotDispatched(OrderStatusChanged::class);
});

it('Quầy quét mã đơn thì đơn chỉ sang Đang giao, giữ shipper đã gán', function () {
    $quay = confirmDeliveryUser(User::IS_STAFF, 'Quầy');
    $shipper = confirmDeliveryUser(User::IS_STAFF, 'Shipper');
    $order = confirmDeliveryOrder(Order::STATUS_PRODUCED, $shipper->id);

    Sanctum::actingAs($quay);

    $this->postJson('/api/v1/user/orders/scan-item', ['code' => $order->code, 'action' => 'deliver'])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonMissingPath('result.is_delivered')
        ->assertJsonPath('result.is_delivering', true);

    $order->refresh();
    expect($order->status)->toBe(Order::STATUS_DELIVERING)
        ->and($order->delivered_at)->toBeNull()
        ->and($order->delivery_user_id)->toBe($shipper->id);
});

it('Quầy quét đơn chưa gán shipper thì tạm gán cho Quầy', function () {
    $quay = confirmDeliveryUser(User::IS_STAFF, 'Quầy');
    $order = confirmDeliveryOrder(Order::STATUS_PRODUCED);

    Sanctum::actingAs($quay);

    $this->postJson('/api/v1/user/orders/scan-item', ['code' => $order->code, 'action' => 'deliver'])->assertOk();

    expect($order->refresh()->delivery_user_id)->toBe($quay->id)
        ->and($order->status)->toBe(Order::STATUS_DELIVERING);
});

it('Quầy quét lại đơn đang giao thì không đổi gì, báo đang giao', function () {
    $quay = confirmDeliveryUser(User::IS_STAFF, 'Quầy');
    $order = confirmDeliveryOrder(Order::STATUS_DELIVERING, $quay->id);
    $logsBefore = $order->statusLogs()->count();

    Sanctum::actingAs($quay);

    $this->postJson('/api/v1/user/orders/scan-item', ['code' => $order->code, 'action' => 'deliver'])
        ->assertOk()
        ->assertJsonPath('result.is_already_delivering', true);

    expect($order->refresh()->status)->toBe(Order::STATUS_DELIVERING)
        ->and($order->statusLogs()->count())->toBe($logsBefore);
});

it('danh sách đơn của khách trả ảnh giao và nhà xe', function () {
    $customer = confirmDeliveryUser();
    $order = confirmDeliveryOrder(Order::STATUS_DELIVERED, null, [
        'user_id' => $customer->id,
        'delivery_carrier' => 'Thành Bưởi',
    ]);
    OrderDeliveryProof::query()->create([
        'order_id' => $order->id,
        'user_id' => $customer->id,
        'url' => '/storage/delivery_proofs/a.jpg',
        'media_type' => 'image',
    ]);

    Sanctum::actingAs($customer);

    $this->getJson('/api/v1/user/orders')
        ->assertOk()
        ->assertJsonPath('data.0.delivery_carrier', 'Thành Bưởi')
        ->assertJsonPath('data.0.delivery_proofs.0.url', '/storage/delivery_proofs/a.jpg');
});
