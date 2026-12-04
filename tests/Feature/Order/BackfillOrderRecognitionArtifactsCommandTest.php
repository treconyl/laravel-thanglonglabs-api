<?php

use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

function createBackfillUser(): User
{
    return User::query()->create([
        'name' => 'Backfill User',
        'username' => 'backfill-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0922000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function createBackfillProduct(): Product
{
    $category = ProductCategory::query()->create([
        'code' => 'CAT-'.fake()->unique()->numerify('###'),
        'name' => 'Backfill Category',
        'is_active' => true,
    ]);

    $faceType = FaceType::query()->create([
        'code' => '4K-'.fake()->unique()->numerify('##'),
        'name' => '4K',
        'is_active' => true,
    ]);

    $frameGroup = FrameGroup::query()->create([
        'code' => 'HK-'.fake()->unique()->numerify('##'),
        'name' => 'Hop kim',
        'is_active' => true,
    ]);

    $frameType = FrameType::query()->create([
        'code' => 'VN-'.fake()->unique()->numerify('##'),
        'name' => 'Vien nhua',
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'PROD-'.fake()->unique()->numerify('###'),
        'name' => 'Backfill Product',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 100000,
        'quantity' => 10,
        'extra_image_price' => 10000,
        'is_active' => true,
    ]);
}

function createBackfillPhoto(User $user, string $orderCode): Order
{
    $product = createBackfillProduct();
    $order = Order::query()->create([
        'code' => $orderCode,
        'user_id' => $user->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'paid',
        'total_amount' => 0,
    ]);

    $item = OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'width_cm' => $product->width_cm,
        'height_cm' => $product->height_cm,
        'face_type_name' => $product->faceType?->name,
        'frame_group_name' => $product->frameGroup?->name,
        'frame_type_name' => $product->frameType?->name,
        'color_name' => $product->color_name,
        'base_price' => $product->price,
        'quantity' => 1,
        'included_quantity' => $product->quantity,
        'uploaded_quantity' => 1,
        'extra_quantity' => 0,
        'extra_image_price' => $product->extra_image_price,
        'line_total' => $product->price,
        'images' => ['/storage/test/order/item_001.jpg'],
    ]);

    OrderItemPhoto::query()->create([
        'order_item_id' => $item->id,
        'code' => $orderCode.'-ITEM'.$item->id.'-IMG001',
        'group_qr_payload' => $orderCode.'-ITEM'.$item->id,
        'sequence' => 1,
        'filename' => 'item_001.jpg',
        'image_fingerprint' => 'ff00ff00ff00ff00',
        'image_embedding' => [1.0, 0.0, 0.0, 0.0],
        'recognition_generated_at' => now(),
    ]);

    return $order;
}

it('dispatches recognition backfill jobs for orders that have photos', function () {
    Bus::fake();

    $user = createBackfillUser();
    $firstOrder = createBackfillPhoto($user, 'OD260323SIG1');
    $secondOrder = createBackfillPhoto($user, 'OD260323SIG2');

    $this->artisan('orders:backfill-recognition-artifacts --chunk=1 --queue=recognition')
        ->assertSuccessful();

    Bus::assertDispatched(GenerateOrderRecognitionArtifactsJob::class, 2);
    Bus::assertDispatched(GenerateOrderRecognitionArtifactsJob::class, function ($job) use ($firstOrder) {
        return $job->orderId === $firstOrder->id;
    });
    Bus::assertDispatched(GenerateOrderRecognitionArtifactsJob::class, function ($job) use ($secondOrder) {
        return $job->orderId === $secondOrder->id;
    });
});
