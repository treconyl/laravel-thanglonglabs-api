<?php

/**
 * `OrderItem::printedPhotoCount()` = số ẢNH / BẢN THẬT SỰ IN RA của một dòng đơn — cột "S.L"
 * của hoá đơn PDF (`OrderController::resolveItemLines`) và số hộp của
 * `orders:fix-photo-box-quantity`.
 *
 * Chuyên mục copy-based (Ảnh Phóng / Ảnh Bàn / Ảnh in giấy bóng) = "in N bản từ cùng 1 ảnh":
 * `quantity` là SỐ BẢN của mỗi ảnh, tổng bản = uploaded × quantity (luật khách chốt
 * 2026-09-03, xem `CopyBasedCopiesPricingTest`).
 *
 * Lỗi đã sửa 13/09/2026: dòng copy-based KHÔNG có `display_size_breakdown` (NULL hoặc rỗng)
 * đọc cột phẳng `included_quantity × quantity` rồi lại bị nhánh copy-based nhân `quantity`
 * thêm lần nữa ⇒ phần định mức thành `included × quantity²`: 3 ảnh × 2 bản ra 8 thay vì 6,
 * 3 ảnh × 3 bản (đơn 2601US) ra 15 thay vì 9. Dòng còn breakdown thì vẫn đúng — nên lỗi nằm
 * im cho tới ngày một dòng mất breakdown.
 *
 * Dòng dựng tay ở đây theo đúng shape `OrderCreationService` ghi ra; ca NULL / rỗng ép cột
 * breakdown bằng SQL THÔ — đúng dạng dữ liệu lịch sử nằm trong DB, không đi qua cast.
 */

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Nhóm copy-based có price == extra_image_price. */
const PRINTED_COUNT_UNIT_PRICE = 16000;

/** Tên đúng như DB production (id 2, 5, 7) — hệ thống nhận copy-based theo TÊN, không theo mã. */
dataset('printed_count_copy_based_categories', [
    'ẢNH PHÓNG' => ['ẢNH PHÓNG'],
    'ẢNH BÀN' => ['ẢNH BÀN'],
    'Ảnh in giấy bóng' => ['Ảnh in giấy bóng'],
]);

dataset('printed_count_copies', [
    '1 bản' => [1],
    '2 bản' => [2],
    '3 bản (đơn 2601US: 3 ảnh × 3 = 9)' => [3],
]);

dataset('printed_count_breakdown_modes', [
    'breakdown đầy đủ' => ['full'],
    'breakdown NULL' => ['null'],
    'breakdown rỗng []' => ['empty'],
]);

function printedCountProduct(string $categoryName): Product
{
    $category = ProductCategory::query()->firstOrCreate(
        ['name' => $categoryName],
        ['code' => 'PC'.substr(md5($categoryName), 0, 6), 'is_active' => true],
    );
    $faceType = FaceType::query()->firstOrCreate(['code' => '4K'], ['name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->firstOrCreate(['code' => 'KV'], ['name' => 'Khong vien', 'is_active' => true]);
    $frameType = FrameType::query()->firstOrCreate(['code' => 'KH'], ['name' => 'Khong khung', 'is_active' => true]);

    return Product::query()->firstOrCreate(['code' => 'PC'.$category->id.'_2030_4K'], [
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'name' => $categoryName.' 20x30 4K',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => PRINTED_COUNT_UNIT_PRICE,
        'quantity' => 1,
        'extra_image_price' => PRINTED_COUNT_UNIT_PRICE,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

function printedCountOrder(int $totalAmount): Order
{
    $owner = User::query()->firstOrCreate(['username' => 'printed-count-owner'], [
        'name' => 'Printed Count Owner',
        'email' => 'printed-count-owner@example.com',
        'phone' => '0916000111',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    return Order::query()->create([
        'code' => 'PC'.substr(md5(uniqid('', true)), 0, 8),
        'user_id' => $owner->id,
        'status' => Order::STATUS_IN_PRODUCTION,
        'total_amount' => $totalAmount,
        'rush' => false,
        'rush_surcharge' => 0,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 * @param  string  $breakdownMode  'full' = giữ breakdown; 'null' / 'empty' = ép cột về NULL / '[]'
 */
function printedCountItem(?Product $product, array $attributes, string $breakdownMode): OrderItem
{
    $item = OrderItem::query()->create([
        'order_id' => printedCountOrder((int) ($attributes['line_total'] ?? 0))->id,
        'product_id' => $product?->id,
        'product_code' => $product?->code ?? 'PC_KHONG_SP',
        'product_name' => $product?->name ?? 'Dong khong san pham',
        'base_price' => PRINTED_COUNT_UNIT_PRICE,
        'extra_image_price' => PRINTED_COUNT_UNIT_PRICE,
        ...$attributes,
    ]);

    match ($breakdownMode) {
        'full' => null,
        'null' => DB::table('order_items')->where('id', $item->id)->update(['display_size_breakdown' => null]),
        'empty' => DB::table('order_items')->where('id', $item->id)->update(['display_size_breakdown' => '[]']),
    };

    return OrderItem::query()->with('product.category')->findOrFail($item->id);
}

/**
 * Breakdown đúng như `OrderCreationService` ghi cho copy-based (định mức 1 ảnh/bộ):
 * `included_total` là YÊU CẦU UPLOAD nên KHÔNG nhân số bản, `extra_quantity` là số BẢN vượt.
 *
 * @return array<int, array<string, mixed>>
 */
function printedCountCopyBasedBreakdown(int $copies, int $uploaded): array
{
    $extraCopies = max($uploaded - 1, 0) * $copies;

    return [[
        'width_cm' => 20,
        'height_cm' => 30,
        'quantity' => 1,
        'product_id' => null,
        'name' => null,
        'included_quantity' => 1,
        'included_total' => 1,
        'uploaded_quantity' => $uploaded,
        'extra_quantity' => $extraCopies,
        'extra_image_price' => PRINTED_COUNT_UNIT_PRICE,
        'extra_price_total' => $extraCopies * PRINTED_COUNT_UNIT_PRICE,
        'extra_discount_total' => 0,
        'extra_increase_total' => 0,
    ]];
}

/** Một dòng copy-based: `$uploaded` ảnh, mỗi ảnh `$copies` bản — số liệu y như đơn thật. */
function printedCountCopyBasedItem(string $categoryName, int $copies, int $uploaded, string $breakdownMode): OrderItem
{
    return printedCountItem(printedCountProduct($categoryName), [
        'quantity' => $copies,
        'included_quantity' => 1,
        'uploaded_quantity' => $uploaded,
        'extra_quantity' => ($uploaded - 1) * $copies,
        'line_total' => $uploaded * $copies * PRINTED_COUNT_UNIT_PRICE,
        'display_size_breakdown' => printedCountCopyBasedBreakdown($copies, $uploaded),
    ], $breakdownMode);
}

function printedCountPlaceOrder(Product $product, int $copies, int $uploaded): TestResponse
{
    $user = User::query()->create([
        'name' => 'Printed Count Api',
        'username' => 'printed-count-api',
        'email' => 'printed-count-api@example.com',
        'phone' => '0916000222',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);
    $user->wallet()->update(['balance' => 1000000]);
    Sanctum::actingAs($user->fresh());

    $folder = $user->draftFolder();
    $images = [];
    foreach (range(1, $uploaded) as $n) {
        Storage::disk('public')->put($folder.'/uploads/printed-count-'.$n.'.jpg', 'img-'.$n);
        $images[] = '/storage/'.$folder.'/uploads/printed-count-'.$n.'.jpg';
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
            'quantity' => $copies,
            'images' => $images,
        ]],
    ]);
}

/**
 * Gọi endpoint hoá đơn thật, bắt lại data controller truyền xuống blade (cách của
 * `InvoiceLineQuantityTest`).
 *
 * @return array<string, mixed>
 */
function printedCountInvoiceData(Order $order): array
{
    $captured = [];

    View::composer('invoices.sales-invoice', function ($view) use (&$captured) {
        $captured = $view->getData();
    });

    test()->get('/api/v1/user/orders/'.$order->id.'/invoice')->assertOk();

    expect($captured)->not->toBeEmpty('Controller không render view hoá đơn.');

    return $captured;
}

it('copy-based: S.L in = số ảnh × số bản — nhân ĐÚNG MỘT LẦN dù breakdown đầy đủ, NULL hay rỗng', function (string $categoryName, int $copies, string $breakdownMode) {
    expect(ProductCategory::isCopyBasedName($categoryName))->toBeTrue();

    $item = printedCountCopyBasedItem($categoryName, $copies, 3, $breakdownMode);
    $rowBefore = (array) DB::table('order_items')->where('id', $item->id)->first();

    // 3 ảnh × 1/2/3 bản = 3/6/9. Lỗi cũ ở ca NULL/rỗng: 1 × bản² + phần vượt = 3/8/15.
    expect($item->printedPhotoCount())->toBe(3 * $copies);

    // Chỉ ĐỌC: không làm bẩn model, không ghi DB — giá, extra_quantity, breakdown y nguyên.
    expect($item->isDirty())->toBeFalse()
        ->and((array) DB::table('order_items')->where('id', $item->id)->first())->toBe($rowBefore);
})->with('printed_count_copy_based_categories')
    ->with('printed_count_copies')
    ->with('printed_count_breakdown_modes');

it('đơn tạo thật qua API: mất breakdown vẫn đếm đúng số ảnh × số bản, tiền và extra không đổi', function (string $categoryName, int $copies) {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');

    $uploaded = 3;
    $prints = $uploaded * $copies;
    $product = printedCountProduct($categoryName);

    printedCountPlaceOrder($product, $copies, $uploaded)
        ->assertOk()
        ->assertJsonPath('status', true);

    $item = OrderItem::query()->with('product.category')->where('product_id', $product->id)->sole();

    // Chốt shape mà bản sửa dựa vào: cột phẳng `included_quantity` = định mức MỘT bộ,
    // breakdown `included_total` CHƯA nhân số bản, `extra_quantity` là số BẢN vượt.
    expect($item->included_quantity)->toBe(1)
        ->and($item->extra_quantity)->toBe(($uploaded - 1) * $copies)
        ->and($item->line_total)->toBe($prints * PRINTED_COUNT_UNIT_PRICE)
        ->and($item->display_size_breakdown)->toHaveCount(1)
        ->and((int) $item->display_size_breakdown[0]['included_total'])->toBe(1)
        ->and((int) $item->display_size_breakdown[0]['extra_quantity'])->toBe(($uploaded - 1) * $copies)
        ->and($item->printedPhotoCount())->toBe($prints);

    $rowBefore = (array) DB::table('order_items')->where('id', $item->id)->first();

    foreach ([null, '[]'] as $lostBreakdown) {
        DB::table('order_items')->where('id', $item->id)->update(['display_size_breakdown' => $lostBreakdown]);

        $lost = OrderItem::query()->with('product.category')->findOrFail($item->id);
        expect($lost->printedPhotoCount())->toBe($prints);
    }

    // Ngoài cột breakdown do chính test ép, không cột nào của dòng đơn hay tổng đơn bị đổi.
    $rowAfter = (array) DB::table('order_items')->where('id', $item->id)->first();
    unset($rowBefore['display_size_breakdown'], $rowAfter['display_size_breakdown']);

    expect($rowAfter)->toBe($rowBefore)
        ->and((int) Order::query()->findOrFail($item->order_id)->total_amount)->toBe($prints * PRINTED_COUNT_UNIT_PRICE);
})->with('printed_count_copy_based_categories')
    ->with('printed_count_copies');

it('hoá đơn: dòng copy-based in S.L = số ảnh × số bản ở đơn giá gốc — kể cả khi mất breakdown', function (string $categoryName, int $copies, string $breakdownMode) {
    $item = printedCountCopyBasedItem($categoryName, $copies, 3, $breakdownMode);
    $order = Order::query()->findOrFail($item->order_id);
    Sanctum::actingAs(User::query()->findOrFail($order->user_id));

    $data = printedCountInvoiceData($order);
    $prints = 3 * $copies;

    // Đơn giá phát sinh = đơn giá sản phẩm ⇒ bố cục (A): gộp hết vào MỘT dòng.
    // Lỗi cũ khi mất breakdown — 2 bản: "4 chiếc × 8.000" + dòng phụ 4 ảnh × 16.000;
    // 3 bản: "15 chiếc × 9.600".
    expect($data['lines'])->toHaveCount(1)
        ->and($data['lines'][0]['quantity'])->toBe($prints)
        ->and($data['lines'][0]['unit_price'])->toBe(PRINTED_COUNT_UNIT_PRICE)
        ->and($data['lines'][0]['amount'])->toBe($prints * PRINTED_COUNT_UNIT_PRICE)
        ->and($data['lines'][0]['is_detail'])->toBeFalse()
        ->and($data['subtotal'])->toBe($prints * PRINTED_COUNT_UNIT_PRICE);
})->with('printed_count_copy_based_categories')
    ->with('printed_count_copies')
    ->with('printed_count_breakdown_modes');

it('chuyên mục KHÔNG copy-based giữ nguyên cách đếm: mỗi ảnh in đúng một tấm', function (string $categoryName, array $sizes) {
    expect(ProductCategory::isCopyBasedName($categoryName))->toBeFalse();

    $product = printedCountProduct($categoryName);
    $includedPerSet = array_sum(array_column($sizes, 'included'));

    foreach ([1, 2, 3] as $sets) {
        // Đủ định mức của `$sets` bộ + 2 ảnh vượt ở cỡ đầu. Chuyên mục thường: breakdown
        // `included_total` ĐÃ nhân số bộ, `extra_quantity` là số ẢNH vượt.
        $breakdown = [];
        foreach ($sizes as $index => $size) {
            $extra = $index === 0 ? 2 : 0;
            $breakdown[] = [
                'width_cm' => $size['w'],
                'height_cm' => $size['h'],
                'quantity' => $size['included'],
                'included_quantity' => $size['included'],
                'included_total' => $size['included'] * $sets,
                'uploaded_quantity' => $size['included'] * $sets + $extra,
                'extra_quantity' => $extra,
                'extra_image_price' => PRINTED_COUNT_UNIT_PRICE,
                'extra_price_total' => $extra * PRINTED_COUNT_UNIT_PRICE,
            ];
        }
        $uploaded = $includedPerSet * $sets + 2;

        foreach (['full', 'null', 'empty'] as $breakdownMode) {
            $item = printedCountItem($product, [
                'quantity' => $sets,
                'included_quantity' => $includedPerSet,
                'uploaded_quantity' => $uploaded,
                'extra_quantity' => 2,
                'line_total' => $uploaded * PRINTED_COUNT_UNIT_PRICE,
                'display_size_breakdown' => $breakdown,
            ], $breakdownMode);

            expect($item->printedPhotoCount())->toBe($uploaded, "{$categoryName}, {$sets} bộ, breakdown {$breakdownMode}");
        }
    }
})->with([
    'ALBUM (10 tờ/cuốn)' => ['ALBUM', [['w' => 25, 'h' => 35, 'included' => 10]]],
    'BỘ KHUNG T (7 ảnh/bộ)' => ['BỘ KHUNG T', [['w' => 15, 'h' => 21, 'included' => 7]]],
    'Bộ khung tự chọn (nhiều cỡ trong một bộ)' => ['Bộ khung tự chọn', [
        ['w' => 20, 'h' => 30, 'included' => 2],
        ['w' => 15, 'h' => 21, 'included' => 3],
    ]],
]);

it('nhánh không breakdown nhân số bộ đúng một lần cả khi dòng mất sản phẩm hoặc định mức 0', function () {
    // Mất sản phẩm (product_id NULL) ⇒ không nhận ra chuyên mục, đếm theo luật thường:
    // 1 ảnh định mức × 3 + 6 bản vượt = 9.
    $orphan = printedCountItem(null, [
        'quantity' => 3,
        'included_quantity' => 1,
        'uploaded_quantity' => 3,
        'extra_quantity' => 6,
        'line_total' => 9 * PRINTED_COUNT_UNIT_PRICE,
    ], 'null');

    expect($orphan->printedPhotoCount())->toBe(9);

    // Định mức 0 (dạng các dòng thử QA-MULTI-2026): chỉ còn phần vượt = 3 ảnh × 3 bản.
    $noQuota = printedCountItem(printedCountProduct('ẢNH PHÓNG'), [
        'quantity' => 3,
        'included_quantity' => 0,
        'uploaded_quantity' => 3,
        'extra_quantity' => 9,
        'line_total' => 9 * PRINTED_COUNT_UNIT_PRICE,
    ], 'null');

    expect($noQuota->printedPhotoCount())->toBe(9);
});
