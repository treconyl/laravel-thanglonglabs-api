<?php

use App\Models\Address;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function ownerStudioAccount(): User
{
    $owner = User::query()->create([
        'name' => 'Chu Cua Hang',
        'shop_name' => 'Studio Example',
        'username' => 'owner-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => '0900000001',
        'password' => Hash::make('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    Address::query()->create([
        'user_id' => $owner->id,
        'name' => 'Studio Example',
        'phone' => '0900000001',
        'address_type' => 'company',
        'address_line' => '12 Nguyen Hue',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700000',
        'is_default' => true,
    ]);

    return $owner->fresh();
}

function staffMemberFor(User $owner): User
{
    return User::query()->create([
        'parent_user_id' => $owner->id,
        'name' => 'Nhan Vien A',
        'username' => 'staff-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => '0900000999',
        'password' => Hash::make('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ])->fresh();
}

function studioOrderProduct(): Product
{
    $category = ProductCategory::query()->create([
        'code' => 'GOA4',
        'name' => 'Anh A4',
        'is_active' => true,
    ]);

    $faceType = FaceType::query()->create(['code' => '4K', 'name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->create(['code' => 'HK', 'name' => 'Hop kim', 'is_active' => true]);
    $frameType = FrameType::query()->create(['code' => 'VN', 'name' => 'Vien nhua', 'is_active' => true]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'SP1',
        'name' => 'San pham 1',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 100000,
        'quantity' => 1,
        'extra_image_price' => 0,
        'is_active' => true,
    ]);
}

it('resolves /me store to the owner account for a staff sub-account', function () {
    $owner = ownerStudioAccount();
    $staff = staffMemberFor($owner);

    Sanctum::actingAs($staff);

    $this->getJson('/api/v1/user/me')
        ->assertOk()
        ->assertJsonPath('result.account_type', 'staff')
        ->assertJsonPath('result.store.id', $owner->id)
        ->assertJsonPath('result.store.shop_name', 'Studio Example')
        ->assertJsonPath('result.store.name', 'Studio Example')
        ->assertJsonPath('result.store.phone', '0900000001')
        ->assertJsonPath('result.store.address.address_line', '12 Nguyen Hue')
        ->assertJsonPath('result.store.address.province', 'Ho Chi Minh');
});

it('resolves /me store to self for an owner account', function () {
    $owner = ownerStudioAccount();

    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/user/me')
        ->assertOk()
        ->assertJsonPath('result.account_type', 'owner')
        ->assertJsonPath('result.store.id', $owner->id)
        ->assertJsonPath('result.store.shop_name', 'Studio Example')
        ->assertJsonPath('result.store.address.address_line', '12 Nguyen Hue');
});

it('returns the owner addresses when a staff sub-account lists addresses', function () {
    $owner = ownerStudioAccount();
    $staff = staffMemberFor($owner);

    Sanctum::actingAs($staff);

    $this->getJson('/api/v1/user/addresses')
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonCount(1, 'result')
        ->assertJsonPath('result.0.address_line', '12 Nguyen Hue');
});

it('snapshots owner shop and address when a staff sub-account creates an order', function () {
    Bus::fake();
    Storage::fake('public');
    $owner = ownerStudioAccount();
    $staff = staffMemberFor($owner);
    Storage::disk('public')->put($owner->draftFolder().'/uploads/p1.jpg', 'image');
    $product = studioOrderProduct();

    Sanctum::actingAs($staff);

    $response = $this->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Giao Studio',
        'delivery_phone' => '0900000001',
        'delivery_address' => '12 Nguyen Hue, Ho Chi Minh',
        'couple_name' => 'Chu re & Co dau',
        'bride_name' => 'Co dau',
        'groom_name' => 'Chu re',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 1,
                'images' => ['/storage/'.$owner->draftFolder().'/uploads/p1.jpg'],
            ],
        ],
    ]);

    $response->assertOk()->assertJsonPath('status', true);

    // user_id phải là nhân viên (truy vết + để nhân viên thấy đơn của mình),
    // nhưng mọi thông tin khách hàng phải snapshot theo tài khoản chủ.
    // Khách tự đặt trên web gửi địa chỉ nhà trong `delivery_address`; OrderCreationService
    // chuyển nó sang `address_line` (đã ghép sẵn tỉnh) và để trống cột nhà xe.
    $this->assertDatabaseHas('orders', [
        'user_id' => $staff->id,
        'shop_name' => 'Studio Example',
        'customer_name' => 'Chu Cua Hang',
        'customer_phone' => '0900000001',
        'address_line' => '12 Nguyen Hue, Ho Chi Minh',
        'province' => null,
        'delivery_address' => null,
        'postal_code' => '700000',
    ]);
});

it('exposes who placed the order plus shop and address in the owner order list', function () {
    Bus::fake();
    Storage::fake('public');
    $owner = ownerStudioAccount();
    $staff = staffMemberFor($owner);
    Storage::disk('public')->put($owner->draftFolder().'/uploads/p1.jpg', 'image');
    $product = studioOrderProduct();

    // Nhân viên đặt đơn hộ cửa hàng.
    Sanctum::actingAs($staff);
    $this->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Giao Studio',
        'delivery_phone' => '0900000001',
        'delivery_address' => '12 Nguyen Hue, Ho Chi Minh',
        'couple_name' => 'Chu re & Co dau',
        'bride_name' => 'Co dau',
        'groom_name' => 'Chu re',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 1,
                'images' => ['/storage/'.$owner->draftFolder().'/uploads/p1.jpg'],
            ],
        ],
    ])->assertOk();

    // Chủ xem danh sách đơn của cả team: thấy rõ đơn của ai + cửa hàng + địa chỉ.
    Sanctum::actingAs($owner);
    $this->getJson('/api/v1/user/orders')
        ->assertOk()
        ->assertJsonPath('data.0.user_name', 'Nhan Vien A')
        ->assertJsonPath('data.0.shop_name', 'Studio Example')
        ->assertJsonPath('data.0.address_line', '12 Nguyen Hue, Ho Chi Minh')
        ->assertJsonPath('data.0.delivery_address', null);
});

it('backfills empty shop and address on old staff orders from the owner', function () {
    Bus::fake();

    $owner = ownerStudioAccount();
    $staff = staffMemberFor($owner);

    // Đơn cũ do nhân viên đặt nhưng thiếu thông tin cửa hàng (mô phỏng bug cũ).
    $order = Order::query()->create([
        'code' => 'OD-OLD-1',
        'user_id' => $staff->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'shop_name' => null,
        'customer_name' => null,
        'delivery_address' => null,
        'address_line' => null,
        'province' => null,
    ]);

    $this->artisan('orders:backfill-shop-info')->assertSuccessful();

    $order->refresh();
    expect($order->shop_name)->toBe('Studio Example');
    expect($order->customer_name)->toBe('Chu Cua Hang');
    expect($order->delivery_address)->toBeNull();
    expect($order->address_line)->toBe('12 Nguyen Hue');
    expect($order->province)->toBe('Ho Chi Minh');
});

it('does not overwrite order fields that already have data during backfill', function () {
    Bus::fake();

    $owner = ownerStudioAccount();
    $staff = staffMemberFor($owner);

    $order = Order::query()->create([
        'code' => 'OD-OLD-2',
        'user_id' => $staff->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'shop_name' => 'Ten rieng da co',
        'delivery_address' => '99 Custom Street',
        'customer_name' => 'Khach le',
    ]);

    $this->artisan('orders:backfill-shop-info')->assertSuccessful();

    $order->refresh();
    expect($order->shop_name)->toBe('Ten rieng da co');
    expect($order->delivery_address)->toBe('99 Custom Street');
    expect($order->customer_name)->toBe('Khach le');
});
