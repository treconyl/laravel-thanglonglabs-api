<?php

use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeUser(string $isStaff = User::IS_USER): User
{
    return User::query()->create([
        'name' => 'U '.fake()->unique()->numerify('####'),
        'username' => 'u-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('09########'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'email_verified_at' => now(),
    ]);
}

function makeShipper(): User
{
    $shipper = makeUser(User::IS_STAFF);

    $role = Role::query()->firstOrCreate(
        ['name' => User::ROLE_SHIPPER],
        ['description' => 'Giao hàng / Shipper'],
    );
    $shipper->roles()->attach($role->id);

    return $shipper;
}

function makeShipperOrder(string $status, ?int $deliveryUserId = null, ?string $code = null): Order
{
    return Order::forceCreate([
        'user_id' => makeUser()->id,
        'code' => $code ?? 'SO'.fake()->unique()->numerify('######'),
        'status' => $status,
        'total_amount' => 100000,
        'delivery_user_id' => $deliveryUserId,
    ]);
}

it('shipper bị chặn (403) khi sửa đơn', function () {
    $shipper = makeShipper();
    $order = makeShipperOrder(Order::STATUS_PRODUCED);

    Sanctum::actingAs($shipper);

    $this->postJson("/api/v1/user/orders/{$order->id}/cancel")->assertForbidden();
    $this->postJson("/api/v1/user/orders/{$order->id}/produced")->assertForbidden();
    $this->putJson("/api/v1/user/orders/{$order->id}/delivery", [])->assertForbidden();
    $this->getJson('/api/v1/user/orders')->assertForbidden();        // xem danh sách toàn bộ: cấm
    $this->postJson('/api/v1/user/orders', [])->assertForbidden();   // tạo đơn: cấm
});

it('shipper chỉ vào được phần giao hàng của khu vực admin', function () {
    $shipper = makeShipper();
    $other = makeUser(User::IS_STAFF);
    makeShipperOrder(Order::STATUS_DELIVERING, $shipper->id, 'SO-ADMIN-MINE');
    makeShipperOrder(Order::STATUS_DELIVERING, $other->id, 'SO-ADMIN-OTHER');

    Sanctum::actingAs($shipper);

    // App giao hàng đăng nhập qua /v1/admin (ForbidShipper allowlist); danh sách đơn
    // bị Admin\OrderController::index khoanh về đơn của chính shipper.
    $this->getJson('/api/v1/admin/me')->assertOk();
    $this->getJson('/api/v1/admin/orders')
        ->assertOk()
        ->assertJsonFragment(['code' => 'SO-ADMIN-MINE'])
        ->assertJsonMissing(['code' => 'SO-ADMIN-OTHER']);

    // Phần quản trị còn lại vẫn cấm.
    $this->getJson('/api/v1/admin/overview')->assertForbidden();
    $this->getJson('/api/v1/admin/materials')->assertForbidden();
    $this->postJson('/api/v1/admin/category', [])->assertForbidden();
});

it('shipper lọc trạng thái ở admin index chỉ trong Order::shipperVisibleStatusList()', function () {
    $shipper = makeShipper();
    makeShipperOrder(Order::STATUS_PRODUCED, $shipper->id, 'SO-F-PRODUCED');
    makeShipperOrder(Order::STATUS_IN_PRODUCTION, $shipper->id, 'SO-F-INPROD');

    Sanctum::actingAs($shipper);

    $this->getJson('/api/v1/admin/orders?status=produced')
        ->assertOk()
        ->assertJsonFragment(['code' => 'SO-F-PRODUCED'])
        ->assertJsonMissing(['code' => 'SO-F-INPROD']);
    $this->getJson('/api/v1/admin/orders?status=in_production')
        ->assertOk()
        ->assertJsonMissing(['code' => 'SO-F-INPROD']);
});

it('gỡ route alias cũ POST /user/orders/{id}/ready-to-ship', function () {
    $order = makeShipperOrder(Order::STATUS_IN_PRODUCTION);
    Sanctum::actingAs(makeUser(User::IS_STAFF));

    $this->postJson("/api/v1/user/orders/{$order->id}/ready-to-ship")->assertNotFound();
});

it('người dùng thường KHÔNG bị forbid.shipper chặn', function () {
    $owner = makeUser(User::IS_USER);

    Sanctum::actingAs($owner);

    // /user/orders được bọc forbid.shipper, nhưng owner không phải shipper nên vẫn vào được.
    $this->getJson('/api/v1/user/orders')->assertOk();
});

it('shipper chỉ xem chi tiết đơn được gán cho mình', function () {
    $shipper = makeShipper();
    $mine = makeShipperOrder(Order::STATUS_DELIVERING, $shipper->id, 'SO-SHOW-MINE');
    $other = makeShipperOrder(Order::STATUS_DELIVERING, makeUser(User::IS_STAFF)->id, 'SO-SHOW-OTHER');

    Sanctum::actingAs($shipper);

    $this->getJson("/api/v1/admin/orders/{$mine->id}")->assertOk()->assertJsonPath('status', true);
    $this->getJson('/api/v1/admin/orders/by-code/SO-SHOW-MINE')->assertOk()->assertJsonPath('status', true);
    $this->getJson("/api/v1/admin/orders/{$other->id}")->assertForbidden();
    $this->getJson('/api/v1/admin/orders/by-code/SO-SHOW-OTHER')->assertForbidden();
});
