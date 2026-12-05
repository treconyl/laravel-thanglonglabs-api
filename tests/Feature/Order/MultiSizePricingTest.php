<?php

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createMultiSizeTestUser(): User
{
    $user = User::query()->create([
        'name' => 'Multi Size User',
        'username' => 'multisize-user',
        'email' => 'multisize-user@example.com',
        'phone' => '0909999999',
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

function createBktProduct(): Product
{
    $category = ProductCategory::query()->create([
        'code' => 'BKT',
        'name' => 'BỘ KHUNG T',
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
        'code' => 'BKT_VN_4K_2S',
        'name' => 'Bo khung T 2 size',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 300000,
        'quantity' => 8,
        'extra_image_price' => 50000,
        'color_name' => 'AL1A',
        'is_active' => true,
        'display_sizes' => [
            [
                'width_cm' => 20,
                'height_cm' => 30,
                'quantity' => 5,
                'extra_image_price' => 70000,
            ],
            [
                'width_cm' => 35,
                'height_cm' => 40,
                'quantity' => 3,
                'extra_image_price' => 80000,
            ],
        ],
    ]);
}

function createBktcProducts(): array
{
    $category = ProductCategory::query()->create([
        'code' => 'BKTC',
        'name' => 'BỘ KHUNG TỰ CHỌN',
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

    $p1 = Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'BKTC_P1',
        'name' => 'Khung tu chon 15x20',
        'width_cm' => 15,
        'height_cm' => 20,
        'price' => 50000,
        'quantity' => 1,
        'extra_image_price' => 7000,
        'is_active' => true,
    ]);

    $p2 = Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'BKTC_P2',
        'name' => 'Khung tu chon 20x30',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 70000,
        'quantity' => 1,
        'extra_image_price' => 8000,
        'is_active' => true,
    ]);

    $p3 = Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'BKTC_P3',
        'name' => 'Khung tu chon 30x40',
        'width_cm' => 30,
        'height_cm' => 40,
        'price' => 100000,
        'quantity' => 2,
        'extra_image_price' => 9000,
        'is_active' => true,
    ]);

    return [$p1, $p2, $p3];
}

it('calculates fixed 2-size BKT pricing and saves size breakdown correctly', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');
    $user = createMultiSizeTestUser();

    foreach (range(1, 10) as $number) {
        Storage::disk('public')->put($user->draftFolder()."/uploads/photo-{$number}.jpg", "image-{$number}");
    }

    $product = createBktProduct();
    Sanctum::actingAs($user);

    $size1Images = collect(range(1, 6))
        ->map(fn ($number) => '/storage/'.$user->draftFolder().'/uploads/photo-'.$number.'.jpg')
        ->all();

    $size2Images = collect(range(7, 10))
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
                'images' => $size1Images,
                'extra_images' => $size2Images,
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.total_amount', 450000)
        ->assertJsonPath('result.items.0.line_total', 450000);

    $orderId = $response->json('result.id');
    $orderItem = OrderItem::query()->where('order_id', $orderId)->first();

    expect($orderItem->display_size_breakdown)->toBeArray();
    expect($orderItem->display_size_breakdown)->toHaveCount(2);
});

it('calculates dynamic BKTC pricing with up to 3 chosen products and syncs split surcharges', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');
    $user = createMultiSizeTestUser();

    foreach (range(1, 7) as $number) {
        Storage::disk('public')->put($user->draftFolder()."/uploads/photo-{$number}.jpg", "image-{$number}");
    }

    [$p1, $p2, $p3] = createBktcProducts();
    Sanctum::actingAs($user);

    // p1: 1 required, upload 2 (1 extra -> 1 * 7,000 = 7,000)
    $images1 = ['/storage/'.$user->draftFolder().'/uploads/photo-1.jpg', '/storage/'.$user->draftFolder().'/uploads/photo-2.jpg'];
    // p2: 1 required, upload 2 (1 extra -> 1 * 8,000 = 8,000)
    $images2 = ['/storage/'.$user->draftFolder().'/uploads/photo-3.jpg', '/storage/'.$user->draftFolder().'/uploads/photo-4.jpg'];
    // p3: 2 required, upload 3 (1 extra -> 1 * 9,000 = 9,000)
    $images3 = ['/storage/'.$user->draftFolder().'/uploads/photo-5.jpg', '/storage/'.$user->draftFolder().'/uploads/photo-6.jpg', '/storage/'.$user->draftFolder().'/uploads/photo-7.jpg'];

    $response = $this->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'bride_name' => 'Cô dâu Test',
        'groom_name' => 'Chú rể Test',
        'items' => [
            [
                'product_id' => $p1->id,
                'extra_product_id' => $p2->id,
                'extra_product_id_3' => $p3->id,
                'quantity' => 1,
                'images' => $images1,
                'extra_images' => $images2,
                'extra_images_3' => $images3,
            ],
        ],
    ]);

    // Base Price = 50,000 + 70,000 + 100,000 = 220,000
    // Extra = 7,000 + 8,000 + 9,000 = 24,000
    // Total = 220,000 + 24,000 = 244,000
    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.total_amount', 244000)
        ->assertJsonPath('result.items.0.line_total', 244000)
        // The "(WxH)" suffix is only added when the size name does not already carry the size.
        ->assertJsonPath('result.items.0.product_name', 'Bộ khung tự chọn: Khung tu chon 15x20, Khung tu chon 20x30, Khung tu chon 30x40');

    $orderId = $response->json('result.id');
    $orderItem = OrderItem::query()->where('order_id', $orderId)->first();

    expect($orderItem->display_size_breakdown)->toBeArray();
    expect($orderItem->display_size_breakdown)->toHaveCount(3);

    // Verify slot 1 breakdown
    expect($orderItem->display_size_breakdown[0]['width_cm'])->toBe(15);
    expect($orderItem->display_size_breakdown[0]['product_id'])->toBe($p1->id);
    expect($orderItem->display_size_breakdown[0]['extra_quantity'])->toBe(1);
    expect($orderItem->display_size_breakdown[0]['extra_price_total'])->toBe(7000);

    // Verify slot 2 breakdown
    expect($orderItem->display_size_breakdown[1]['width_cm'])->toBe(20);
    expect($orderItem->display_size_breakdown[1]['product_id'])->toBe($p2->id);
    expect($orderItem->display_size_breakdown[1]['extra_quantity'])->toBe(1);
    expect($orderItem->display_size_breakdown[1]['extra_price_total'])->toBe(8000);

    // Verify slot 3 breakdown
    expect($orderItem->display_size_breakdown[2]['width_cm'])->toBe(30);
    expect($orderItem->display_size_breakdown[2]['product_id'])->toBe($p3->id);
    expect($orderItem->display_size_breakdown[2]['extra_quantity'])->toBe(1);
    expect($orderItem->display_size_breakdown[2]['extra_price_total'])->toBe(9000);

    // Verify accountant sync payload splits PHU_THU_ANH correctly into 3 rows
    $job = new SyncOrderToAccountantJob($orderId);
    $reflection = new ReflectionClass($job);
    $method = $reflection->getMethod('buildPayload');
    $method->setAccessible(true);
    $order = Order::with(['items', 'user'])->find($orderId);
    $payload = $method->invoke($job, $order);

    $phuThuLines = collect($payload['items'])->where('product_code', 'PHU_THU_ANH')->values();
    expect($phuThuLines)->toHaveCount(3);

    expect($phuThuLines[0]['product_name'])->toContain('15x20');
    expect($phuThuLines[0]['quantity'])->toBe(1);
    expect($phuThuLines[0]['unit_price'])->toBe(7000);

    expect($phuThuLines[1]['product_name'])->toContain('20x30');
    expect($phuThuLines[1]['quantity'])->toBe(1);
    expect($phuThuLines[1]['unit_price'])->toBe(8000);

    expect($phuThuLines[2]['product_name'])->toContain('30x40');
    expect($phuThuLines[2]['quantity'])->toBe(1);
    expect($phuThuLines[2]['unit_price'])->toBe(9000);
});

it('rejects BKTC order if size-specific uploaded images are fewer than required quantity', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');
    $user = createMultiSizeTestUser();

    // p1 requires 1, upload 0
    // p2 requires 1, upload 1
    // p3 requires 2, upload 2
    foreach (range(1, 3) as $number) {
        Storage::disk('public')->put($user->draftFolder()."/uploads/photo-{$number}.jpg", "image-{$number}");
    }

    [$p1, $p2, $p3] = createBktcProducts();
    Sanctum::actingAs($user);

    $images1 = [];
    $images2 = ['/storage/'.$user->draftFolder().'/uploads/photo-1.jpg'];
    $images3 = ['/storage/'.$user->draftFolder().'/uploads/photo-2.jpg', '/storage/'.$user->draftFolder().'/uploads/photo-3.jpg'];

    $response = $this->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'bride_name' => 'Cô dâu Test',
        'groom_name' => 'Chú rể Test',
        'items' => [
            [
                'product_id' => $p1->id,
                'extra_product_id' => $p2->id,
                'extra_product_id_3' => $p3->id,
                'quantity' => 1,
                'images' => $images1,
                'extra_images' => $images2,
                'extra_images_3' => $images3,
            ],
        ],
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('status', false)
        ->assertJsonPath('errors.items.0.product_id', $p1->id)
        ->assertJsonPath('errors.items.0.message', 'Sản phẩm 1 còn: cỡ 15x20 thiếu 1/1 ảnh');
});
