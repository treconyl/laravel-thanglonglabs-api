<?php

use App\Jobs\Order\DeleteOriginalOrderImagesJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('deletes original order images and keeps webp preview files', function () {
    Storage::fake('public');

    // Create paths
    $originalPath = '2026/05/31/guest/ODTEST-01/test.jpg';
    $previewPath = '2026/05/31/guest/ODTEST-01/test_preview.webp';

    // Put files in fake storage
    Storage::disk('public')->put($originalPath, 'original file content');
    Storage::disk('public')->put($previewPath, 'preview file content');

    // Verify they exist
    expect(Storage::disk('public')->exists($originalPath))->toBeTrue();
    expect(Storage::disk('public')->exists($previewPath))->toBeTrue();

    // Create a mock user
    $user = User::query()->create([
        'name' => 'Test User',
        'username' => 'test-user',
        'email' => 'test-user@example.com',
        'phone' => '0900000000',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
    ]);

    // Create model dependencies to satisfy schema constraints
    $category = ProductCategory::query()->create([
        'code' => 'GOA4',
        'name' => 'Anh A4 khung go',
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

    $product = Product::query()->create([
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

    $order = Order::query()->create([
        'code' => 'ODTEST',
        'user_id' => $user->id,
        'status' => Order::STATUS_CREATED,
        'total_amount' => 1000,
    ]);

    $item = OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'line_total' => 1000,
        'quantity' => 1,
        'images' => ['/storage/' . $previewPath],
    ]);

    // Dispatch and handle the job
    $job = new DeleteOriginalOrderImagesJob($order->id);
    $job->handle();

    // Verify original is deleted
    expect(Storage::disk('public')->exists($originalPath))->toBeFalse();
    
    // Verify preview is still there
    expect(Storage::disk('public')->exists($previewPath))->toBeTrue();
});
