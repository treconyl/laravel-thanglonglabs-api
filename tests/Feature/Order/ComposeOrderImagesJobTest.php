<?php

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\ImageComposerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * Build a minimal order + item carrying the given preview image URLs.
 */
function composeJobTestOrder(array $imageUrls, string $categoryName = 'Anh A4 khung go', ?string $faceTypeName = null): Order
{
    $user = User::query()->create([
        'name' => 'Test User',
        'username' => 'test-user',
        'email' => 'test-user@example.com',
        'phone' => '0900000000',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
    ]);

    $category = ProductCategory::query()->create([
        'code' => 'GOA4',
        'name' => $categoryName,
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

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'line_total' => 1000,
        'quantity' => 1,
        'width_cm' => 35,
        'height_cm' => 50,
        'face_type_name' => $faceTypeName,
        'images' => $imageUrls,
    ]);

    return $order;
}

/**
 * A composer that records the images it was asked to compose instead of
 * calling the remote upscale service.
 */
function composeJobTestComposer(): ImageComposerService
{
    return new class extends ImageComposerService
    {
        /** @var array<int, array<string, mixed>> */
        public array $received = [];

        public function composeImages(
            array $images,
            string $orderCode = '',
            string $customerName = '',
            bool $rush = false,
            string $barcode = '',
            bool $isStaffRush = false,
            ?string $priorityMark = null,
            bool $isLab = false,
            ?string $deliveryNotes = null
        ): array {
            $this->received = $images;

            return ['success' => true];
        }
    };
}

it('sends the original full-res image to the composer, not the _preview thumbnail', function () {
    Storage::fake('public');

    $dir = 'February2026/06/test-user/ODTEST/35x50_khung_go';
    $originalPath = $dir.'/35x50_khung_go_001.jpg';
    $previewPath = $dir.'/35x50_khung_go_001_preview.webp';

    // The original sits right next to the preview, exactly as moveOrderItemImages() leaves it.
    Storage::disk('public')->put($originalPath, 'ORIGINAL full-res bytes');
    Storage::disk('public')->put($previewPath, 'tiny preview bytes');

    // Order item only ever stores the preview URL.
    $order = composeJobTestOrder(['/storage/'.$previewPath]);

    $composer = composeJobTestComposer();
    (new ComposeOrderImagesJob($order))->handle($composer);

    $base = rtrim(config('app.url'), '/');

    expect($composer->received)->toHaveCount(1)
        ->and($composer->received[0]['url'])->toBe($base.'/storage/'.$originalPath)
        ->and($composer->received[0]['url'])->not->toContain('_preview');
});

it('falls back to the preview URL when the original is no longer on disk', function () {
    Storage::fake('public');

    $dir = 'February2026/06/test-user/ODTEST/35x50_khung_go';
    $previewPath = $dir.'/35x50_khung_go_001_preview.webp';

    // Only the preview survives (e.g. original already cleaned up).
    Storage::disk('public')->put($previewPath, 'tiny preview bytes');

    $order = composeJobTestOrder(['/storage/'.$previewPath]);

    $composer = composeJobTestComposer();
    (new ComposeOrderImagesJob($order))->handle($composer);

    $base = rtrim(config('app.url'), '/');

    expect($composer->received)->toHaveCount(1)
        ->and($composer->received[0]['url'])->toBe($base.'/storage/'.$previewPath);
});

it('forwards the item copies (số lượng bản) to the composer', function () {
    Storage::fake('public');

    $dir = 'February2026/06/test-user/ODTEST/35x50_khung_go';
    $previewPath = $dir.'/35x50_khung_go_001_preview.webp';
    Storage::disk('public')->put($previewPath, 'preview bytes');

    $order = composeJobTestOrder(['/storage/'.$previewPath]);
    // Khách đặt 2 bản (vd 2 khung ảnh phóng).
    $order->items()->update(['quantity' => 2]);

    $composer = composeJobTestComposer();
    (new ComposeOrderImagesJob($order))->handle($composer);

    expect($composer->received)->toHaveCount(1)
        ->and($composer->received[0]['copies'])->toBe(2);
});

// Thư mục ảnh bên máy xưởng đặt tên theo `face_type`. Album in trên chính giấy PP như
// "ảnh in giấy PP" nên giữ nguyên tên giấy thì hai loại việc rơi chung thư mục "Giấy PP".
it('gửi nhãn "album" thay tên giấy cho dòng đơn thuộc danh mục ALBUM', function () {
    Storage::fake('public');

    $dir = 'February2026/06/test-user/ODTEST/25x35_album';
    $previewPath = $dir.'/25x35_album_001_preview.webp';
    Storage::disk('public')->put($previewPath, 'preview bytes');

    $order = composeJobTestOrder(['/storage/'.$previewPath], 'ALBUM', 'Giấy PP');

    $composer = composeJobTestComposer();
    (new ComposeOrderImagesJob($order))->handle($composer);

    expect($composer->received)->toHaveCount(1)
        ->and($composer->received[0]['face_type'])->toBe('album');
});

it('giữ nguyên tên giấy cho dòng đơn KHÔNG phải album dù cũng in giấy PP', function () {
    Storage::fake('public');

    $dir = 'February2026/06/test-user/ODTEST/25x35_giay_pp';
    $previewPath = $dir.'/25x35_giay_pp_001_preview.webp';
    Storage::disk('public')->put($previewPath, 'preview bytes');

    $order = composeJobTestOrder(['/storage/'.$previewPath], 'Anh in giay bong', 'Giấy PP');

    $composer = composeJobTestComposer();
    (new ComposeOrderImagesJob($order))->handle($composer);

    expect($composer->received)->toHaveCount(1)
        ->and($composer->received[0]['face_type'])->toBe('Giấy PP');
});

// Các test ở trên dùng composer giả nên KHÔNG phủ được bước ImageComposerService
// ánh xạ mảng $images sang body HTTP — chính chỗ đã đánh rơi group_qr_payload.
// Test này bắn qua Http::fake để soi body thật gửi sang máy xưởng.
it('sends the group qr payload (mã QR đơn con) in the real /compose HTTP body', function () {
    Storage::fake('public');
    Http::fake([
        '*/compose' => Http::response(['success' => true, 'order_code' => 'ODTEST'], 202),
    ]);

    $dir = 'February2026/06/test-user/ODTEST/35x50_khung_go';
    $previewPath = $dir.'/35x50_khung_go_001_preview.webp';
    Storage::disk('public')->put($previewPath, 'preview bytes');

    $order = composeJobTestOrder(['/storage/'.$previewPath]);
    $item = $order->items()->first();

    // Ảnh có mã ảnh + mã QR nhóm đúng như createPhotoCodes() sinh lúc tạo đơn.
    // ComposeOrderImagesJob khớp photo theo basename của filename.
    OrderItemPhoto::query()->create([
        'order_item_id' => $item->id,
        'code' => $order->code.'-01-001',
        'group_qr_payload' => $order->code.'-ITEM'.$item->id,
        'sequence' => 1,
        'filename' => '35x50_khung_go_001_preview.webp',
    ]);

    (new ComposeOrderImagesJob($order->fresh()))->handle(app(ImageComposerService::class));

    Http::assertSent(function ($request) use ($order, $item) {
        $body = $request->data();
        $image = $body['images'][0] ?? [];

        return str_ends_with($request->url(), '/compose')
            && ($image['photo_code'] ?? null) === $order->code.'-01-001'
            && ($image['group_qr_payload'] ?? null) === $order->code.'-ITEM'.$item->id;
    });
});

it('forwards the rush flag and omits sheet/dpi params from the compose payload', function () {
    Storage::fake('public');
    Http::fake([
        '*/compose' => Http::response([
            'success' => true,
            'order_code' => 'ODTEST',
            'status' => 'processing',
        ], 202),
    ]);

    $dir = 'February2026/06/test-user/ODTEST/35x50_khung_go';
    $previewPath = $dir.'/35x50_khung_go_001_preview.webp';
    Storage::disk('public')->put($previewPath, 'preview bytes');

    $order = composeJobTestOrder(['/storage/'.$previewPath]);
    $order->update(['rush' => true]);

    (new ComposeOrderImagesJob($order))->handle(app(ImageComposerService::class));

    Http::assertSent(function ($request) {
        $body = $request->data();

        return str_ends_with($request->url(), '/compose')
            && ($body['rush'] ?? null) === true
            && ($body['priority_mark'] ?? null) === 'red'
            && ! array_key_exists('sheet_width_cm', $body)
            && ! array_key_exists('max_height_cm', $body)
            && ! array_key_exists('dpi', $body);
    });
});

// Xưởng upscale cần biết danh mục từng ảnh để vận hành chọn danh mục nào được AI upscale.
// Soi body HTTP thật (không phải composer giả) vì ImageComposerService ánh xạ lại từng ảnh.
it('sends category_code and category_name per image in the real /compose HTTP body', function () {
    Storage::fake('public');
    Http::fake([
        '*/compose' => Http::response(['success' => true, 'order_code' => 'ODTEST'], 202),
    ]);

    $dir = 'February2026/06/test-user/ODTEST/35x50_khung_go';
    $previewWithCategory = $dir.'/35x50_khung_go_001_preview.webp';
    $previewNoCategory = $dir.'/35x50_khung_go_002_preview.webp';
    Storage::disk('public')->put($previewWithCategory, 'preview bytes');
    Storage::disk('public')->put($previewNoCategory, 'preview bytes');

    // Item 1: có sản phẩm + danh mục (code GOA4).
    $order = composeJobTestOrder(['/storage/'.$previewWithCategory], 'Anh A4 khung go');

    // Item 2: dòng đơn không gắn sản phẩm ⇒ không có danh mục.
    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => null,
        'product_code' => 'CUSTOM',
        'product_name' => 'Dong tu do',
        'line_total' => 1000,
        'quantity' => 1,
        'width_cm' => 10,
        'height_cm' => 15,
        'images' => ['/storage/'.$previewNoCategory],
    ]);

    (new ComposeOrderImagesJob($order->fresh()))->handle(app(ImageComposerService::class));

    Http::assertSent(function ($request) {
        $images = $request->data()['images'] ?? [];

        return str_ends_with($request->url(), '/compose')
            && count($images) === 2
            && ($images[0]['category_code'] ?? 'missing') === 'GOA4'
            && ($images[0]['category_name'] ?? 'missing') === 'Anh A4 khung go'
            && array_key_exists('category_code', $images[1])
            && $images[1]['category_code'] === null
            && array_key_exists('category_name', $images[1])
            && $images[1]['category_name'] === null;
    });
});
