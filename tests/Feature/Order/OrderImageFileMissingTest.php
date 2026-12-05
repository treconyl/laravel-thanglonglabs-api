<?php

use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Jobs\Order\SendOrderPushJob;
use App\Jobs\Order\StartOrderProcessingJob;
use App\Jobs\SyncOrderToAccountantJob;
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
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Đơn 2600LC (2026-08-20): một ảnh bị xoá khỏi đĩa TRƯỚC lúc bấm tạo đơn, khâu dọn
 * ảnh lặng lẽ giữ nguyên URL tạm đã chết, `original_images` = null, rồi máy in ở
 * xưởng nhận bản `_preview.webp` mờ. Từ giờ tạo đơn phải bị chặn thẳng.
 */
function createMissingImageCustomer(): User
{
    $user = User::query()->create([
        'name' => 'Khach anh mat',
        'username' => 'missing-image-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0916000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    $user->wallet()->update(['balance' => 10000000]);

    return $user->fresh();
}

function createMissingImageProduct(): Product
{
    $category = ProductCategory::query()->create([
        'code' => 'MISSA4',
        'name' => 'Anh A4 kiem tra anh mat',
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => '4K', 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'HK', 'name' => 'Hop kim', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'VN', 'name' => 'Vien nhua', 'is_active' => true])->id,
        'code' => 'MISSA4_VN_4K_02',
        'name' => 'Anh A4 kiem tra 2 anh',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 200000,
        'quantity' => 2,
        'extra_image_price' => 10000,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

/**
 * Đặt đơn 2 ảnh, nhưng chỉ ghi lên đĩa đúng $filesOnDisk ảnh đầu.
 */
function postOrderWithImageFiles(int $filesOnDisk): TestResponse
{
    Bus::fake([
        ComposeOrderImagesJob::class,
        GenerateOrderRecognitionArtifactsJob::class,
        StartOrderProcessingJob::class,
        SendOrderPushJob::class,
        SyncOrderToAccountantJob::class,
        CreateAccountantInvoiceJob::class,
    ]);
    Storage::fake('public');

    $customer = createMissingImageCustomer();
    $images = [];
    foreach (range(1, 2) as $number) {
        $relative = $customer->draftFolder()."/SHOP TEST/orders/August2026/20/{$number}_preview.webp";
        $images[] = '/storage/'.$relative;

        if ($number <= $filesOnDisk) {
            Storage::disk('public')->put($relative, "preview-{$number}");
        }
    }

    Sanctum::actingAs($customer);

    return test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'items' => [
            [
                'product_id' => createMissingImageProduct()->id,
                'quantity' => 1,
                'images' => $images,
            ],
        ],
    ]);
}

it('blocks order creation when an uploaded image is no longer on the server', function () {
    $response = postOrderWithImageFiles(filesOnDisk: 1);

    $response->assertStatus(422)
        ->assertJsonPath('status', false)
        ->assertJsonPath('errors.items.0.item_index', 0)
        ->assertJsonPath('errors.items.0.missing_quantity', 1)
        ->assertJsonPath('errors.items.0.uploaded_quantity', 1)
        ->assertJsonPath('errors.items.0.required_quantity', 2);

    expect($response->json('message'))->toContain('không còn trên máy chủ')
        ->and($response->json('errors.items.0.message'))->toContain('tải lại');

    // Chặn nghĩa là KHÔNG có đơn nào ra đời, không phải tạo rồi báo lỗi.
    expect(Order::query()->count())->toBe(0);
});

it('creates the order as usual when every image file is still on disk', function () {
    $response = postOrderWithImageFiles(filesOnDisk: 2);

    $response->assertOk()->assertJsonPath('status', true);

    $order = Order::query()->firstOrFail();
    $item = $order->items()->firstOrFail();

    expect($item->images)->toHaveCount(2)
        // Ảnh đã được dọn vào thư mục đơn, không còn nằm ở đường dẫn upload tạm.
        ->and($item->images[0])->not->toContain('/orders/August2026/');
});
