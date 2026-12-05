<?php

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createPricedUser(): User
{
    $user = User::query()->create([
        'name' => 'Order User',
        'username' => 'order-user',
        'email' => 'order-user@example.com',
        'phone' => '0901111222',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    $user->wallet()->update(['balance' => 1000000]);

    return $user->fresh();
}

function createOrderProduct(): Product
{
    // Every photo category is copy-based now (`ProductCategory::isCopyBasedName()`); a set of
    // distinct framed photos is "Bộ Khung T", where `quantity` means sets, not copies.
    $category = ProductCategory::query()->create([
        'code' => 'BK',
        'name' => 'Bộ Khung T',
        'is_active' => true,
    ]);

    $faceType = FaceType::query()->create([
        'code' => '4K',
        'name' => '4K',
        'is_active' => true,
    ]);

    $frameGroup = FrameGroup::query()->create([
        'code' => 'HK',
        'name' => 'Hop kim',
        'is_active' => true,
    ]);

    $frameType = FrameType::query()->create([
        'code' => 'VN',
        'name' => 'Vien nhua',
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'GOA4_VN_4K_10',
        'name' => 'Anh A4 go vien nhua 4K 10 anh',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 250000,
        'quantity' => 10,
        'extra_image_price' => 15000,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

it('creates an order from product pricing and calculates extra images', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');
    $user = createPricedUser();

    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-1.jpg', 'one');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-2.jpg', 'two');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-3.jpg', 'three');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-4.jpg', 'four');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-5.jpg', 'five');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-6.jpg', 'six');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-7.jpg', 'seven');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-8.jpg', 'eight');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-9.jpg', 'nine');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-10.jpg', 'ten');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-11.jpg', 'eleven');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-12.jpg', 'twelve');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-13.jpg', 'thirteen');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-14.jpg', 'fourteen');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-15.jpg', 'fifteen');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-16.jpg', 'sixteen');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-17.jpg', 'seventeen');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-18.jpg', 'eighteen');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-19.jpg', 'nineteen');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-20.jpg', 'twenty');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-21.jpg', 'twenty-one');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-22.jpg', 'twenty-two');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-23.jpg', 'twenty-three');
    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-24.jpg', 'twenty-four');

    $product = createOrderProduct();
    Sanctum::actingAs($user);

    $images = collect(range(1, 24))
        ->map(fn ($number) => '/storage/'.$user->draftFolder().'/uploads/photo-'.$number.'.jpg')
        ->all();

    $response = $this->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'bride_name' => 'Cô dâu Test',
        'groom_name' => 'Chú rể Test',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 2,
                'images' => $images,
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonMissingPath('result.payment_status')
        ->assertJsonPath('result.total_amount', 560000)
        ->assertJsonPath('result.items.0.product_id', $product->id)
        ->assertJsonPath('result.items.0.included_quantity', 10)
        ->assertJsonPath('result.items.0.uploaded_quantity', 24)
        ->assertJsonPath('result.items.0.extra_quantity', 4)
        ->assertJsonPath('result.items.0.extra_image_price', 15000)
        ->assertJsonPath('result.items.0.line_total', 560000);

    $this->assertDatabaseHas('order_items', [
        'product_id' => $product->id,
        'product_code' => 'GOA4_VN_4K_10',
        'included_quantity' => 10,
        'uploaded_quantity' => 24,
        'extra_quantity' => 4,
        'line_total' => 560000,
        'frame_group_name' => 'Hop kim',
        'color_name' => 'AL1A',
    ]);

    $this->assertDatabaseHas('orders', [
        'user_id' => $user->id,
        'payment_status' => 'unpaid',
        'total_amount' => 560000,
    ]);

    expect((int) $user->fresh()->wallet->balance)->toBe(1000000);
});

it('rejects order items when uploaded images are fewer than required quantity', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');
    $user = createPricedUser();

    foreach (range(1, 6) as $number) {
        Storage::disk('public')->put($user->draftFolder().'/uploads/photo-'.$number.'.jpg', 'image-'.$number);
    }

    $product = createOrderProduct();
    Sanctum::actingAs($user);

    $images = collect(range(1, 6))
        ->map(fn ($number) => '/storage/'.$user->draftFolder().'/uploads/photo-'.$number.'.jpg')
        ->all();

    $response = $this->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'bride_name' => 'Cô dâu Test',
        'groom_name' => 'Chú rể Test',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 1,
                'images' => $images,
            ],
        ],
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('status', false)
        ->assertJsonPath('errors.items.0.product_id', $product->id)
        ->assertJsonPath('errors.items.0.required_quantity', 10)
        ->assertJsonPath('errors.items.0.uploaded_quantity', 6)
        ->assertJsonPath('errors.items.0.missing_quantity', 4)
        ->assertJsonPath('errors.items.0.message', 'Sản phẩm 1 còn thiếu 4/10 ảnh');

    $this->assertDatabaseCount('orders', 0);
    $this->assertDatabaseCount('order_items', 0);
});

it('rejects order creation if user status is not ACTIVE', function ($status) {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');
    $user = createPricedUser();

    $user->update(['status' => $status]);
    $product = createOrderProduct();
    Sanctum::actingAs($user);

    Storage::disk('public')->put($user->draftFolder().'/uploads/photo-1.jpg', 'one');
    $images = ['/storage/'.$user->draftFolder().'/uploads/photo-1.jpg'];

    $response = $this->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'bride_name' => 'Cô dâu Test',
        'groom_name' => 'Chú rể Test',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 1,
                'images' => array_pad($images, 10, '/storage/'.$user->draftFolder().'/uploads/photo-1.jpg'),
            ],
        ],
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Tài khoản của bạn chưa được kích hoạt. Vui lòng liên hệ quản trị viên để được phê duyệt.');

    $this->assertDatabaseCount('orders', 0);
    $this->assertDatabaseCount('order_items', 0);
})->with([
    User::PENDING,
    User::INACTIVE,
    User::BANNED,
]);
