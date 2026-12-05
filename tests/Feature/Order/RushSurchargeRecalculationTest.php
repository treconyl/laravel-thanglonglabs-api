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
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Số liệu dùng chung — chọn sao cho 10% KHÔNG tròn số, để `round()` thực sự
 * bị kiểm tra chứ không phải trùng hợp chia hết.
 *
 * Gói cơ bản: 250.000đ, bao gồm 10 ảnh. Ảnh vượt: 15.555đ/ảnh.
 *   10 ảnh → 250.000 → phụ phí 25.000        → tổng 275.000
 *   13 ảnh → 250.000 + 3 × 15.555 = 296.665  → phụ phí round(29.666,5) = 29.667
 *                                            → tổng 326.332
 */
const RUSH_BASE_PRICE = 250000;

const RUSH_INCLUDED_IMAGES = 10;

const RUSH_EXTRA_IMAGE_PRICE = 15555;

const RUSH_SUBTOTAL_10 = 250000;

const RUSH_SUBTOTAL_13 = 296665;

const RUSH_SYNC_ENDPOINT = 'http://accountant.example.test/api/order-sync';

/**
 * Chặn mọi job nền: chúng đều bắn HTTP ra AI PC / kế toán, mà `TestCase`
 * đã bật `Http::preventStrayRequests()`.
 */
function fakeRushBackgroundJobs(): void
{
    Bus::fake([
        ComposeOrderImagesJob::class,
        GenerateOrderRecognitionArtifactsJob::class,
        StartOrderProcessingJob::class,
        SendOrderPushJob::class,
        SyncOrderToAccountantJob::class,
        CreateAccountantInvoiceJob::class,
    ]);
}

function createRushCustomer(int $rushLimit): User
{
    $user = User::query()->create([
        'name' => 'Rush Customer',
        'username' => 'rush-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0915000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
        'rush_limit' => $rushLimit,
    ]);

    $user->wallet()->update(['balance' => 10000000]);

    return $user->fresh();
}

/**
 * Sản phẩm 1 cỡ, không phải Album / Ảnh phóng / BKTC → giá = base + ảnh vượt,
 * không dính phụ kiện nào nên không cần `SettingField`.
 */
function createRushPricingProduct(): Product
{
    $category = ProductCategory::query()->create([
        'code' => 'RUSHA4',
        'name' => 'Anh A4 khung go rush',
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
        'code' => 'RUSHA4_VN_4K_10',
        'name' => 'Anh A4 go vien nhua 4K 10 anh',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => RUSH_BASE_PRICE,
        'quantity' => RUSH_INCLUDED_IMAGES,
        'extra_image_price' => RUSH_EXTRA_IMAGE_PRICE,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

/**
 * @return array<int, string>
 */
function rushPhotoUrls(int $count): array
{
    return collect(range(1, $count))
        ->map(static fn (int $number) => '/storage/'.auth()->user()->draftFolder()."/uploads/rush-photo-{$number}.jpg")
        ->all();
}

function seedRushPhotoFiles(int $count): void
{
    Storage::fake('public');

    foreach (range(1, $count) as $number) {
        Storage::disk('public')->put(auth()->user()->draftFolder()."/uploads/rush-photo-{$number}.jpg", "image-{$number}");
    }
}

/**
 * Tạo đơn THẬT qua endpoint khách hàng (không forceCreate) để phụ phí gấp
 * được sinh ra đúng đường mà production đi.
 */
function createRushOrderViaApi(int $imageCount, bool $rush): Order
{
    $product = createRushPricingProduct();

    $response = test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'bride_name' => 'Cô dâu Test',
        'groom_name' => 'Chú rể Test',
        'rush' => $rush,
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 1,
                'images' => rushPhotoUrls($imageCount),
            ],
        ],
    ]);

    $response->assertOk()->assertJsonPath('status', true);

    return Order::query()->findOrFail($response->json('result.id'));
}

/**
 * Gọi endpoint sửa ảnh trong cửa sổ 20' — đúng thao tác khách hàng làm.
 */
function updateRushOrderImages(Order $order, int $imageCount): TestResponse
{
    $orderItem = $order->items()->firstOrFail();

    // Like the real client: keep the item's CURRENT (already moved) images and append new
    // drafts. The original draft URLs no longer exist once the order was created.
    $current = $orderItem->images;
    $images = $imageCount <= count($current)
        ? array_slice($current, 0, $imageCount)
        : [...$current, ...array_slice(rushPhotoUrls($imageCount), count($current))];

    return test()->putJson("/api/v1/user/orders/{$order->id}/items", [
        'items' => [
            [
                'id' => $orderItem->id,
                'images' => $images,
            ],
        ],
    ]);
}

/**
 * Chạy job sync THẬT (chỉ chặn ở tầng HTTP) rồi bắt payload đã gửi đi.
 *
 * @return array<string, mixed>
 */
function syncRushOrderAndCapturePayload(Order $order): array
{
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', RUSH_SYNC_ENDPOINT);
    Config::set('services.accountant_sync.token', 'test-token');

    Http::fake([
        RUSH_SYNC_ENDPOINT => Http::response(['status' => true, 'message' => 'Success'], 200),
    ]);

    $order->update(['status' => Order::STATUS_PRODUCED]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    $payload = [];
    Http::assertSent(function ($request) use (&$payload) {
        $payload = $request->data();

        return true;
    });

    return $payload;
}

it('tính lại phụ phí gấp khi sửa items làm TĂNG tiền hàng', function () {
    fakeRushBackgroundJobs();

    // rush_limit = 0 → đơn gấp đầu tiên đã vượt hạn mức → có thu phụ phí.
    $user = createRushCustomer(rushLimit: 0);
    Sanctum::actingAs($user);
    seedRushPhotoFiles(13);

    $order = createRushOrderViaApi(imageCount: 10, rush: true);

    expect((int) $order->rush_surcharge)->toBe(25000)
        ->and((int) $order->total_amount)->toBe(RUSH_SUBTOTAL_10 + 25000);

    updateRushOrderImages($order, 13)
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.total_amount', 326332)
        ->assertJsonPath('result.rush_surcharge', 29667);

    $order->refresh();
    $subtotal = (int) $order->items()->sum('line_total');

    expect($subtotal)->toBe(RUSH_SUBTOTAL_13)
        // round(296.665 × 0,10) = round(29.666,5) = 29.667
        ->and((int) $order->rush_surcharge)->toBe(29667)
        ->and((int) $order->rush_surcharge)->toBe((int) round($subtotal * Order::RUSH_SURCHARGE_RATE))
        ->and((int) $order->total_amount)->toBe(326332)
        ->and((int) $order->total_amount)->toBe($subtotal + (int) $order->rush_surcharge);
});

it('tính lại phụ phí gấp khi sửa items làm GIẢM tiền hàng', function () {
    fakeRushBackgroundJobs();

    $user = createRushCustomer(rushLimit: 0);
    Sanctum::actingAs($user);
    seedRushPhotoFiles(13);

    $order = createRushOrderViaApi(imageCount: 13, rush: true);

    expect((int) $order->rush_surcharge)->toBe(29667)
        ->and((int) $order->total_amount)->toBe(326332);

    updateRushOrderImages($order, 10)
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.total_amount', 275000)
        ->assertJsonPath('result.rush_surcharge', 25000);

    $order->refresh();
    $subtotal = (int) $order->items()->sum('line_total');

    expect($subtotal)->toBe(RUSH_SUBTOTAL_10)
        ->and((int) $order->rush_surcharge)->toBe(25000)
        ->and((int) $order->rush_surcharge)->toBe((int) round($subtotal * Order::RUSH_SURCHARGE_RATE))
        ->and((int) $order->total_amount)->toBe(275000)
        ->and((int) $order->total_amount)->toBe($subtotal + (int) $order->rush_surcharge);
});

it('không tự đẻ phụ phí trên đơn KHÔNG gấp khi sửa items', function () {
    fakeRushBackgroundJobs();

    $user = createRushCustomer(rushLimit: 0);
    Sanctum::actingAs($user);
    seedRushPhotoFiles(13);

    $order = createRushOrderViaApi(imageCount: 10, rush: false);

    expect((int) $order->rush_surcharge)->toBe(0)
        ->and((int) $order->total_amount)->toBe(RUSH_SUBTOTAL_10);

    updateRushOrderImages($order, 13)
        ->assertOk()
        ->assertJsonPath('result.total_amount', RUSH_SUBTOTAL_13)
        ->assertJsonPath('result.rush_surcharge', 0);

    $order->refresh();
    $subtotal = (int) $order->items()->sum('line_total');

    expect($subtotal)->toBe(RUSH_SUBTOTAL_13)
        ->and((int) $order->rush_surcharge)->toBe(0)
        ->and((int) $order->total_amount)->toBe(RUSH_SUBTOTAL_13);
});

it('giữ phụ phí = 0 cho đơn gấp còn trong hạn mức miễn phí khi sửa items', function () {
    fakeRushBackgroundJobs();

    // rush_limit = 5, khách chưa dùng đơn gấp nào → miễn phí.
    $user = createRushCustomer(rushLimit: 5);
    Sanctum::actingAs($user);
    seedRushPhotoFiles(13);

    $order = createRushOrderViaApi(imageCount: 10, rush: true);

    expect((bool) $order->rush)->toBeTrue()
        ->and((int) $order->rush_surcharge)->toBe(0)
        ->and((int) $order->total_amount)->toBe(RUSH_SUBTOTAL_10);

    updateRushOrderImages($order, 13)
        ->assertOk()
        ->assertJsonPath('result.total_amount', RUSH_SUBTOTAL_13)
        ->assertJsonPath('result.rush_surcharge', 0);

    $order->refresh();

    expect((bool) $order->rush)->toBeTrue()
        ->and((int) $order->rush_surcharge)->toBe(0)
        ->and((int) $order->total_amount)->toBe(RUSH_SUBTOTAL_13);
});

it('BẤT BIẾN VÀNG: sau khi sửa items, sum(items[].line_total) === order.total_amount trong payload kế toán', function () {
    fakeRushBackgroundJobs();

    $user = createRushCustomer(rushLimit: 0);
    Sanctum::actingAs($user);
    seedRushPhotoFiles(13);

    $order = createRushOrderViaApi(imageCount: 10, rush: true);
    updateRushOrderImages($order, 13)->assertOk();

    $order->refresh();

    $payload = syncRushOrderAndCapturePayload($order);

    $items = collect($payload['items']);

    // Dòng sản phẩm + dòng phụ thu ảnh vượt + dòng phụ phí gấp
    expect($items->pluck('product_code')->all())->toBe([
        'RUSHA4_VN_4K_10',
        'PHU_THU_ANH',
        'PHU_THU_GAP',
    ]);

    expect($items->firstWhere('product_code', 'PHU_THU_ANH')['line_total'])->toBe(3 * RUSH_EXTRA_IMAGE_PRICE)
        ->and($items->firstWhere('product_code', 'PHU_THU_GAP')['line_total'])->toBe(29667);

    // ================= BẤT BIẾN VÀNG =================
    // Đây chính là thứ lỗi cũ phá vỡ: total_amount rơi mất phụ phí trong khi
    // cột rush_surcharge (→ dòng PHU_THU_GAP) vẫn giữ số cũ.
    expect($items->sum('line_total'))->toBe(326332)
        ->and($items->sum('line_total'))->toBe($payload['order']['total_amount'])
        ->and($payload['order']['total_amount'])->toBe((int) $order->total_amount)
        ->and($payload['order']['rush_surcharge'])->toBe((int) $order->rush_surcharge);
    // =================================================
});

it('updateDelivery vẫn idempotent sau khi sửa items (bỏ tick gấp không bị trừ 2 lần)', function () {
    fakeRushBackgroundJobs();

    $user = createRushCustomer(rushLimit: 0);
    Sanctum::actingAs($user);
    seedRushPhotoFiles(13);

    $order = createRushOrderViaApi(imageCount: 10, rush: true);
    updateRushOrderImages($order, 13)->assertOk();

    $order->refresh();
    expect((int) $order->total_amount)->toBe(326332);

    // Bỏ tick gấp → tổng phải về ĐÚNG tiền hàng mới (296.665), không phải
    // 296.665 − 25.000 (phụ phí cũ bị trừ lần hai).
    test()->putJson("/api/v1/user/orders/{$order->id}/delivery", [
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'rush' => false,
    ])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.total_amount', RUSH_SUBTOTAL_13)
        ->assertJsonPath('result.rush_surcharge', 0);

    $order->refresh();
    $subtotal = (int) $order->items()->sum('line_total');

    expect((bool) $order->rush)->toBeFalse()
        ->and((int) $order->rush_surcharge)->toBe(0)
        ->and((int) $order->total_amount)->toBe($subtotal);

    // Tick gấp lại → phụ phí tính trên ĐÚNG tiền hàng sau khi sửa.
    test()->putJson("/api/v1/user/orders/{$order->id}/delivery", [
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'rush' => true,
    ])->assertOk();

    $order->refresh();

    expect((int) $order->rush_surcharge)->toBe(29667)
        ->and((int) $order->total_amount)->toBe(326332)
        ->and((int) $order->total_amount)->toBe($subtotal + (int) $order->rush_surcharge);
});
