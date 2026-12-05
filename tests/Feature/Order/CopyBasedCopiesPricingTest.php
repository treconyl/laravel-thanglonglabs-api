<?php

/**
 * Chuyên mục "copy-based" (Ảnh Phóng / Ảnh Bàn / Ảnh in giấy bóng) = "in N bản từ cùng 1 ảnh".
 * `order_items.quantity` ở đây là SỐ BẢN khách yêu cầu cho MỖI ảnh — chính là con số đi vào
 * hậu tố `_xN` của tên file và field `copies` của payload `/compose`.
 *
 * Luật khách chốt 2026-09-03:
 *     tổng bản       = uploaded × quantity
 *     bản đã bao gồm = included_total × quantity      (mọi SP copy-based đều included = 1)
 *     bản phát sinh  = (uploaded - included_total) × quantity
 *     tổng tiền      = tổng bản × đơn giá             (price == extra_image_price ở nhóm này)
 *
 * Bug đã sửa (đơn #26013S, #26013Q ngày 2026-09-03): ảnh vượt KHÔNG được nhân số bản, nên
 * tiền ra như `quantity + uploaded - 1` bản. Khách gửi 3 ảnh ×2 bản bị thu tiền 4 bản.
 */

use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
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
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Đơn giá dùng chung cho cả file — nhóm copy-based có price == extra_image_price. */
const COPIES_UNIT_PRICE = 16000;

function createCopiesUser(): User
{
    $user = User::query()->create([
        'name' => 'Copies User',
        'username' => 'copies-user',
        'email' => 'copies-user@example.com',
        'phone' => '0902223334',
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

/**
 * @param  string  $categoryName  Tên chuyên mục — `OrderCreationService::isCopyBasedCategory()`
 *                                so khớp BẰNG chuỗi này (đã hạ chữ thường), không theo code.
 */
function createCopiesProduct(string $categoryName = 'Ảnh Phóng', int $includedQuantity = 1): Product
{
    // Mã danh mục chạy theo BỘ ĐẾM chứ không random, cho khỏi vỡ UNIQUE
    // `product_categories.code` (PriceAdjustmentTest đã đỏ đúng kiểu này ngày 10/09/2026).
    // Mã face/frame/sản phẩm bên dưới vẫn CỐ ĐỊNH: assert ở test 'gửi kế toán dòng
    // PHU_THU_ANH' soi thẳng `product_code = 'CB_2030_4K'`, nên helper này chỉ được gọi
    // MỘT lần trong một test.
    static $seq = 0;
    $seq++;

    $category = ProductCategory::query()->create([
        'code' => 'CB'.$seq,
        'name' => $categoryName,
        'is_active' => true,
    ]);

    $faceType = FaceType::query()->create(['code' => '4K', 'name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->create(['code' => 'KV', 'name' => 'Khong vien', 'is_active' => true]);
    $frameType = FrameType::query()->create(['code' => 'KH', 'name' => 'Khong khung', 'is_active' => true]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'CB_2030_4K',
        'name' => 'Anh phong 20x30 4K',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => COPIES_UNIT_PRICE,
        'quantity' => $includedQuantity,
        'extra_image_price' => COPIES_UNIT_PRICE,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

function placeCopiesOrder(Product $product, int $quantity, int $uploaded)
{
    $folder = auth()->user()->draftFolder();
    $images = [];
    foreach (range(1, $uploaded) as $n) {
        Storage::disk('public')->put($folder.'/uploads/copies-'.$n.'.jpg', 'img-'.$n);
        $images[] = '/storage/'.$folder.'/uploads/copies-'.$n.'.jpg';
    }

    return test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'bride_name' => 'Cô dâu Test',
        'groom_name' => 'Chú rể Test',
        'items' => [[
            'product_id' => $product->id,
            'quantity' => $quantity,
            'images' => $images,
        ]],
    ]);
}

it('thu tiền đúng bằng (số ảnh × số bản) cho chuyên mục copy-based', function (int $quantity, int $uploaded) {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');

    $user = createCopiesUser();
    $product = createCopiesProduct();
    Sanctum::actingAs($user);

    $response = placeCopiesOrder($product, $quantity, $uploaded);

    $totalPrints = $uploaded * $quantity;          // tổng bản thực tế
    $extraPrints = ($uploaded - 1) * $quantity;    // bản phát sinh (included luôn = 1)
    $expectedTotal = $totalPrints * COPIES_UNIT_PRICE;

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.total_amount', $expectedTotal)
        ->assertJsonPath('result.items.0.quantity', $quantity)
        ->assertJsonPath('result.items.0.included_quantity', 1)
        ->assertJsonPath('result.items.0.uploaded_quantity', $uploaded)
        ->assertJsonPath('result.items.0.extra_quantity', $extraPrints)
        ->assertJsonPath('result.items.0.line_total', $expectedTotal);

    // Bất biến khách chốt: tổng tiền = số bản thực tế × đơn giá.
    expect((int) $response->json('result.total_amount'))->toBe($totalPrints * COPIES_UNIT_PRICE);

    // Tiền bộ cơ bản + tiền phát sinh phải cộng đúng ra tổng.
    expect($quantity * COPIES_UNIT_PRICE + $extraPrints * COPIES_UNIT_PRICE)->toBe($expectedTotal);

    $this->assertDatabaseHas('order_items', [
        'product_id' => $product->id,
        'quantity' => $quantity,
        'uploaded_quantity' => $uploaded,
        'extra_quantity' => $extraPrints,
        'line_total' => $expectedTotal,
    ]);

    // `display_size_breakdown` là thứ SyncOrderToAccountantJob đọc lại để dựng dòng
    // PHU_THU_ANH — số ở đó phải khớp, không chỉ mỗi `line_total`.
    $breakdown = Order::query()->latest('id')->first()->items->first()->display_size_breakdown;
    expect((int) $breakdown[0]['extra_quantity'])->toBe($extraPrints);
    expect((int) $breakdown[0]['extra_price_total'])->toBe($extraPrints * COPIES_UNIT_PRICE);

    // HỒI QUY công thức cũ `quantity + uploaded - 1` (bug 2026-09-03). Chỉ so khi hai công
    // thức thật sự ra số khác nhau — với quantity=1 hoặc uploaded=1 chúng trùng nhau.
    $oldWrongTotal = ($quantity + $uploaded - 1) * COPIES_UNIT_PRICE;
    if ($oldWrongTotal !== $expectedTotal) {
        expect((int) $response->json('result.total_amount'))->not->toBe($oldWrongTotal);
    }
})->with([
    'quantity=1, uploaded=1 -> 1 ban = 16.000' => [1, 1],
    'quantity=1, uploaded=3 -> 3 ban = 48.000' => [1, 3],
    'quantity=2, uploaded=1 -> 2 ban = 32.000' => [2, 1],
    'quantity=2, uploaded=3 -> 6 ban = 96.000 (ca don 26013S)' => [2, 3],
    'quantity=5, uploaded=3 -> 15 ban = 240.000' => [5, 3],
]);

it('gửi kế toán dòng PHU_THU_ANH đúng số BẢN và đơn giá', function () {
    // HD follow-up of a successful SO is out of scope here (see tests/Pest.php).
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class, CreateAccountantInvoiceJob::class]);
    Storage::fake('public');
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');
    Http::fake(['http://accountant.example.test/api/order-sync' => Http::response(['status' => true], 200)]);

    $user = createCopiesUser();
    $product = createCopiesProduct();
    Sanctum::actingAs($user);

    // Đúng ca khách báo: 3 ảnh, mỗi ảnh ×2 bản.
    placeCopiesOrder($product, 2, 3)->assertOk();

    $order = Order::query()->latest('id')->first();
    $order->forceFill(['status' => Order::STATUS_PRODUCED])->saveQuietly();

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $items = $request->data()['items'] ?? [];
        $goods = collect($items)->firstWhere('product_code', 'CB_2030_4K');
        $extra = collect($items)->firstWhere('product_code', 'PHU_THU_ANH');

        return $goods !== null
            && (int) $goods['quantity'] === 2                    // 2 bản của ảnh đã bao gồm
            && (int) $goods['unit_price'] === COPIES_UNIT_PRICE
            && (int) $goods['line_total'] === 2 * COPIES_UNIT_PRICE
            && $extra !== null
            && (int) $extra['quantity'] === 4                    // (3-1) ảnh × 2 bản
            && (int) $extra['unit_price'] === COPIES_UNIT_PRICE
            && (int) $extra['line_total'] === 4 * COPIES_UNIT_PRICE
            // Bất biến vàng: tổng các dòng == tiền khách trả.
            && collect($items)->sum('line_total') === 6 * COPIES_UNIT_PRICE;
    });
});

it('KHÔNG nhân số bản cho chuyên mục thường (ảnh vượt là ảnh khác nhau)', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');

    $user = createCopiesUser();
    // Chuyên mục thường (KHÔNG copy-based, KHÔNG album — album còn được cộng 1 ảnh bìa
    // vào định mức nên không dùng làm mẫu đối chứng được) → mỗi bộ cần đủ ảnh riêng.
    // Mọi chuyên mục ảnh khác nay đều copy-based (`ProductCategory::isCopyBasedName()`).
    $product = createCopiesProduct('Bộ Khung T', 2);
    Sanctum::actingAs($user);

    // 2 bộ × 2 ảnh kèm = 4 ảnh bắt buộc; gửi 6 ảnh => vượt 2 ẢNH, mỗi ảnh in 1 bản.
    $response = placeCopiesOrder($product, 2, 6);

    $expectedTotal = 2 * COPIES_UNIT_PRICE + 2 * COPIES_UNIT_PRICE;

    $response->assertOk()
        ->assertJsonPath('result.items.0.uploaded_quantity', 6)
        ->assertJsonPath('result.items.0.extra_quantity', 2)   // 2, KHÔNG phải 2×2
        ->assertJsonPath('result.items.0.line_total', $expectedTotal);
});
