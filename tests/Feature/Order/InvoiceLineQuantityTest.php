<?php

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Bố cục bảng hàng hoá của hoá đơn PDF (khách chốt 2026-09-09).
 *
 * **Mỗi sản phẩm đúng MỘT dòng đánh số**; mọi khoản phát sinh của nó (ảnh/tờ vượt, hộp
 * đựng, chân đế, lót album) là **dòng phụ không đánh số** ngay bên dưới (`is_detail`).
 * Sản phẩm giống hệt nhau trong cùng đơn được gộp làm một, cộng dồn số lượng.
 *
 * Cột "S.L":
 *   - hàng bán theo BỘ (album, bộ khung T, bộ khung tự chọn) → **số bộ**;
 *   - còn lại → **số ảnh in ra**, KHÔNG phải `order_items.quantity` (đơn 2600IB #809 từng
 *     ghi S.L = 1 cho dòng 3 ảnh trong khi Thành tiền vẫn thu đủ 525.000 = 3 × 175.000).
 *
 * Mọi con số trên bảng đều là số **RÒNG** — đơn giá đã cộng khoản tăng / trừ chiết khấu
 * riêng của khách. Ba bất biến được khoá ở đây, đúng thứ khách cầm hoá đơn lên cộng nhẩm:
 *   1. `S.L × Đơn giá = Thành tiền` cho TỪNG dòng, kể cả dòng phụ;
 *   2. `Σ Thành tiền = Σ order_items.line_total`;
 *   3. không dòng nào âm.
 *
 * Cách kiểm HTML thay vì byte PDF: xem docblock `InvoicePdfRushSurchargeTest`.
 */
const INVOICE_LINES_VIEW = 'invoices.sales-invoice';

function createLineQuantityOwner(string $suffix): User
{
    return User::query()->create([
        'name' => 'Invoice Lines Owner'.$suffix,
        'username' => 'invoice-lines'.$suffix,
        'email' => 'invoice-lines'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0917000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

/**
 * Dựng thẳng đơn ở trạng thái dữ liệu cần kiểm — đang test tầng in hoá đơn,
 * không phải luồng tạo đơn.
 *
 * @param  array<int, array<string, mixed>>  $items
 */
function createLineQuantityOrder(User $owner, array $items): Order
{
    $order = Order::query()->create([
        'code' => 'OD'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => Order::STATUS_IN_PRODUCTION,
        'total_amount' => array_sum(array_column($items, 'line_total')),
        'rush' => false,
        'rush_surcharge' => 0,
    ]);

    foreach ($items as $index => $item) {
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_code' => 'INVLINE'.($index + 1),
            'product_name' => $item['product_name'] ?? ('San pham '.($index + 1)),
            ...$item,
        ]);
    }

    return $order->fresh();
}

/**
 * Gọi endpoint thật, bắt lại data controller truyền xuống blade rồi render HTML.
 *
 * @return array{0: string, 1: array<string, mixed>, 2: TestResponse}
 */
function renderInvoiceLinesFor(Order $order): array
{
    $captured = [];

    View::composer(INVOICE_LINES_VIEW, function ($view) use (&$captured) {
        $captured = $view->getData();
    });

    $response = test()->get('/api/v1/user/orders/'.$order->id.'/invoice');

    expect($captured)->not->toBeEmpty('Controller không render view hoá đơn.');

    $html = View::make(INVOICE_LINES_VIEW, $captured)->render();

    return [$html, $captured, $response];
}

it('gộp hai dòng cùng mã thành một và in SỐ ẢNH IN RA — đơn 2600IB', function () {
    $owner = createLineQuantityOwner('-2600ib');

    // Đúng shape của đơn #809 (2600IB): cùng một SKU AP60904KVB 60x90.
    $order = createLineQuantityOrder($owner, [
        // 1 ảnh in 2 bản → quantity 2, không có ảnh vượt.
        [
            'product_name' => 'AP60904KVB - 60x90',
            'base_price' => 175000,
            'quantity' => 2,
            'included_quantity' => 1,
            'uploaded_quantity' => 1,
            'extra_quantity' => 0,
            'extra_image_price' => 175000,
            'line_total' => 350000,
        ],
        // 3 ảnh khác nhau → quantity 1 + 2 ảnh vượt. ĐÂY là dòng từng ghi S.L = 1.
        [
            'product_name' => 'AP60904KVB - 60x90',
            'base_price' => 175000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 3,
            'extra_quantity' => 2,
            'extra_image_price' => 175000,
            'line_total' => 525000,
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data, $response] = renderInvoiceLinesFor($order);

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');

    // Cùng mã, cùng đơn giá ⇒ MỘT dòng chung số lượng (khách chốt 09/09/2026).
    // Ảnh vượt cùng đơn giá nên gộp thẳng vào S.L, không đẻ dòng phụ.
    expect($data['lines'])->toHaveCount(1);

    expect($data['lines'][0]['quantity'])->toBe(5)   // 2 bản + 3 ảnh
        ->and($data['lines'][0]['unit_price'])->toBe(175000)
        ->and($data['lines'][0]['amount'])->toBe(875000)
        ->and($data['lines'][0]['is_detail'])->toBeFalse();

    // Đuôi cỡ " - 60x90" do hệ thống nối thêm phải bị cắt.
    expect($data['lines'][0]['name'])->toBe('AP60904KVB');

    expect($data['subtotal'])->toBe(875000)
        ->and($data['discountTotal'])->toBe(0)
        ->and($data['total'])->toBe(875000);

    // Whole quantities print as integers, not "5,00".
    expect($html)->toContain('<td class="num">5</td>')
        ->and($html)->not->toContain('5,00')
        ->and($html)->toContain('875.000')
        ->and($html)->not->toContain('- 60x90');
});

it('mỗi dòng luôn tự nhân đúng: S.L × Đơn giá = Thành tiền', function () {
    $owner = createLineQuantityOwner('-multiply');

    $order = createLineQuantityOrder($owner, [
        [
            'base_price' => 175000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 3,
            'extra_quantity' => 2,
            'extra_image_price' => 175000,
            'line_total' => 525000,
        ],
        // Có phụ kiện: chân đế đi thành DÒNG PHỤ riêng, không còn giấu trong Đơn giá.
        [
            'base_price' => 80000,
            'quantity' => 2,
            'included_quantity' => 1,
            'uploaded_quantity' => 2,
            'extra_quantity' => 0,
            'extra_image_price' => 80000,
            'has_stand' => true,
            'stand_price' => 20000,
            'line_total' => 200000,
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceLinesFor($order);

    foreach ($data['lines'] as $line) {
        expect($line['quantity'] * $line['unit_price'])->toBe($line['amount']);
    }

    // Đơn giá dòng chính là giá SẢN PHẨM, không cộng lẫn chân đế: 80.000 chứ không 100.000.
    expect($data['lines'][1]['unit_price'])->toBe(80000)
        ->and($data['lines'][1]['quantity'])->toBe(2)
        ->and($data['lines'][1]['is_detail'])->toBeFalse();

    expect($data['lines'][2]['name'])->toBe('Thêm chân đế')
        ->and($data['lines'][2]['quantity'])->toBe(2)
        ->and($data['lines'][2]['unit_price'])->toBe(20000)
        ->and($data['lines'][2]['is_detail'])->toBeTrue();

    // Bảng hàng hoá phải khớp tiền thật của đơn.
    expect($data['subtotal'])->toBe(725000)
        ->and($data['total'])->toBe(725000);

    expect($html)->toContain('Thêm chân đế');
});

it('KHÔNG gộp ảnh vượt vào S.L khi đơn giá phát sinh khác đơn giá sản phẩm', function () {
    $owner = createLineQuantityOwner('-split');

    // Gộp lại sẽ ra "3 ảnh × 160.000" — một đơn giá bình quân chưa từng có trong bảng giá.
    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'Bo khung nhieu co',
            'base_price' => 200000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 3,
            'extra_quantity' => 2,
            'extra_image_price' => 140000,
            'line_total' => 480000,
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'])->toHaveCount(2);

    expect($data['lines'][0]['quantity'])->toBe(1)
        ->and($data['lines'][0]['unit_price'])->toBe(200000)
        ->and($data['lines'][0]['amount'])->toBe(200000)
        ->and($data['lines'][0]['is_detail'])->toBeFalse();

    expect($data['lines'][1]['name'])->toBe('Thêm ảnh')
        ->and($data['lines'][1]['quantity'])->toBe(2)
        ->and($data['lines'][1]['unit_price'])->toBe(140000)
        ->and($data['lines'][1]['amount'])->toBe(280000)
        ->and($data['lines'][1]['is_detail'])->toBeTrue();

    foreach ($data['lines'] as $line) {
        expect($line['quantity'] * $line['unit_price'])->toBe($line['amount']);
    }

    expect($data['subtotal'])->toBe(480000)
        ->and($data['total'])->toBe(480000);

    expect($html)->toContain('Thêm ảnh');
});

/**
 * Yêu cầu khách 09/09/2026 cho BỘ KHUNG T: giữ tên bộ ở dòng chính, ảnh phát sinh nằm ở
 * dòng phụ riêng — "không gộp phần ảnh phát sinh vào tên sản phẩm chính; phải giữ sản phẩm
 * chính và phần phát sinh thành 2 dòng riêng để dễ đọc và dễ kiểm tra". Khách in 2 bộ thì
 * S.L là 2.
 *
 * Khác BKTC (bộ khung TỰ CHỌN, nhiều cỡ trong một bộ) — loại đó gộp hết vào một dòng, xem
 * test "bộ khung tự chọn chỉ được kèm ghi chú chân đế".
 */
it('bộ khung T: dòng chính là SỐ BỘ, ảnh phát sinh nằm ở dòng phụ', function () {
    $owner = createLineQuantityOwner('-bo-khung-t');

    $category = ProductCategory::query()->create(['code' => 'BKT', 'name' => 'Bộ Khung T', 'is_active' => true]);
    $faceType = FaceType::query()->create(['code' => '4K', 'name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->create(['code' => 'NK', 'name' => 'Nẹp Khung', 'is_active' => true]);
    $frameType = FrameType::query()->create(['code' => 'NK1', 'name' => 'NK1', 'is_active' => true]);
    $product = Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'T14KNK1',
        'name' => 'T1 4K NK1',
        'width_cm' => 15,
        'height_cm' => 21,
        'price' => 250000,
        'quantity' => 7,
        'extra_image_price' => 40000,
        'is_active' => true,
    ]);

    // 2 bộ × 250.000 + 2 ảnh vượt × 40.000 = 580.000.
    $order = createLineQuantityOrder($owner, [
        [
            'product_id' => $product->id,
            'product_name' => 'T1 4K NK1 - T1 - 7 ảnh 15x21',
            'base_price' => 250000,
            'quantity' => 2,
            'included_quantity' => 7,
            'uploaded_quantity' => 16,
            'extra_quantity' => 2,
            'extra_image_price' => 40000,
            'line_total' => 580000,
            'display_size_breakdown' => [
                ['width_cm' => 15, 'height_cm' => 21, 'included_total' => 14, 'uploaded_quantity' => 16, 'extra_quantity' => 2, 'extra_image_price' => 40000, 'extra_price_total' => 80000],
            ],
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'])->toHaveCount(2);

    // Tên bộ giữ nguyên, KHÔNG nuốt phần ảnh phát sinh vào đây, và đuôi mã kỹ thuật
    // "- T1 - 7 ảnh 15x21" bị cắt.
    expect($data['lines'][0]['name'])->toBe('T1 4K NK1')
        ->and($data['lines'][0]['unit'])->toBe('bộ')
        ->and($data['lines'][0]['quantity'])->toBe(2)
        ->and($data['lines'][0]['unit_price'])->toBe(250000)
        ->and($data['lines'][0]['is_detail'])->toBeFalse();

    expect($data['lines'][1]['name'])->toBe('Thêm ảnh 15x21')
        ->and($data['lines'][1]['unit'])->toBe('ảnh')
        ->and($data['lines'][1]['quantity'])->toBe(2)
        ->and($data['lines'][1]['unit_price'])->toBe(40000)
        ->and($data['lines'][1]['is_detail'])->toBeTrue();

    foreach ($data['lines'] as $line) {
        expect($line['quantity'] * $line['unit_price'])->toBe($line['amount']);
    }

    expect($data['subtotal'])->toBe(580000);

    expect($html)->toContain('T1 4K NK1')
        ->and($html)->toContain('Thêm ảnh 15x21')
        ->and($html)->not->toContain('7 ảnh 15x21');
});

/**
 * Từ 2026-08-17 chiết khấu khách–sản phẩm ăn CẢ phụ thu ảnh vượt, nên `discount_amount`
 * của dòng có thể lớn hơn hẳn tiền một bộ. Bất biến phải giữ nguyên: mỗi dòng tự nhân đúng
 * và Σ(Thành tiền) = Σ `order_items.line_total`.
 */
it('giữ phép nhân từng dòng khi chiết khấu ăn cả ảnh vượt — đơn gộp được', function () {
    $owner = createLineQuantityOwner('-ck-gop');

    // B15214KNK3A: 40.000đ/ảnh, 1 bộ + 11 ảnh vượt, chiết khấu 8.300đ/ảnh × 12 = 99.600.
    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'B15214KNK3A',
            'base_price' => 40000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 12,
            'extra_quantity' => 11,
            'extra_image_price' => 40000,
            'discount_amount' => 99600,
            'line_total' => 380400,
        ],
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceLinesFor($order);

    // Chiết khấu ăn sang phụ thu tới mức tách dòng phụ ra là in nhiều tiền hơn thực thu
    // ⇒ gộp mọi ảnh vào MỘT dòng, và đơn giá là giá RÒNG 31.700 (= 40.000 − 8.300).
    expect($data['lines'])->toHaveCount(1)
        ->and($data['lines'][0]['quantity'])->toBe(12)
        ->and($data['lines'][0]['unit_price'])->toBe(31700)
        ->and($data['lines'][0]['amount'])->toBe(380400)
        ->and($data['lines'][0]['discount'])->toBe(99600);

    expect($data['lines'][0]['quantity'] * $data['lines'][0]['unit_price'])->toBe($data['lines'][0]['amount']);
    expect($data['subtotal'])->toBe(380400);
});

it('giữ tổng đúng khi chiết khấu ăn cả ảnh vượt — đơn phải tách dòng', function () {
    $owner = createLineQuantityOwner('-ck-tach');

    // Đơn giá ảnh vượt (30.000) khác đơn giá bộ (200.000) → không gộp được.
    // 200.000 + 2×30.000 − 8.300×7 = 201.900.
    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'AP5ANH',
            'base_price' => 200000,
            'quantity' => 1,
            'included_quantity' => 5,
            'uploaded_quantity' => 7,
            'extra_quantity' => 2,
            'extra_image_price' => 30000,
            'discount_amount' => 58100,
            'line_total' => 201900,
        ],
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'])->toHaveCount(2);

    foreach ($data['lines'] as $line) {
        expect($line['quantity'] * $line['unit_price'])->toBe($line['amount'])
            ->and($line['discount'])->toBeGreaterThanOrEqual(0);
    }

    expect($data['subtotal'])->toBe(201900);
});

/**
 * Bộ khung tự chọn (BKTC) in gọn thành "BKTC <số ảnh>a <cỡ> - …" (khách chốt 2026-09-09),
 * còn ảnh vượt của từng cỡ đi thành dòng phụ.
 *
 * Đơn 2600JI (17/08/2026) là ca thật khách phản ánh: gửi 3 ảnh cỡ 15x21 và 3 ảnh cỡ 13x18
 * nhưng hoá đơn chỉ hiện 2 ảnh mỗi loại, vì mỗi cỡ đã kèm sẵn 1 ảnh trong giá bộ. Nay số
 * ảnh THẬT của từng cỡ nằm ngay trong tên hàng.
 *
 * Tổng tiền cũ đã đúng; bản vá chỉ đổi cách trình bày nên tổng phải giữ nguyên 345.000.
 */
it('in bộ khung tự chọn thành "BKTC 1a 30x45 - 3a 15x21 - 3a 13x18" — đơn 2600JI', function () {
    $owner = createLineQuantityOwner('-bktc-2600ji');

    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'Bộ khung tự chọn: BKTC3045SANNK1 (30x45), BKTC1521SANNK1 (15x21), BKTC1318SANNK1 (13x18)',
            'base_price' => 195000,   // 120.000 + 40.000 + 35.000
            'quantity' => 1,
            'included_quantity' => 3,
            'uploaded_quantity' => 7,
            'extra_quantity' => 4,
            'extra_image_price' => 120000,
            'line_total' => 345000,
            'display_size_breakdown' => [
                ['width_cm' => 30, 'height_cm' => 45, 'name' => 'BKTC3045SANNK1', 'included_total' => 1, 'uploaded_quantity' => 1, 'extra_quantity' => 0, 'extra_image_price' => 120000, 'extra_price_total' => 0],
                ['width_cm' => 15, 'height_cm' => 21, 'name' => 'BKTC1521SANNK1', 'included_total' => 1, 'uploaded_quantity' => 3, 'extra_quantity' => 2, 'extra_image_price' => 40000, 'extra_price_total' => 80000],
                ['width_cm' => 13, 'height_cm' => 18, 'name' => 'BKTC1318SANNK1', 'included_total' => 1, 'uploaded_quantity' => 3, 'extra_quantity' => 2, 'extra_image_price' => 35000, 'extra_price_total' => 70000],
            ],
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceLinesFor($order);

    // ĐÚNG MỘT dòng: BKTC bán theo BỘ, giá bộ đã tự cộng số ảnh × giá của từng cỡ bên
    // trong (khách chốt 09/09/2026). Không tách "Thêm ảnh 15x21" ra dòng phụ nữa — bộ 7
    // khung sẽ đọc thành 3 mặt hàng rời trong khi khách đặt và trả tiền theo bộ.
    expect($data['lines'])->toHaveCount(1);

    // Số ảnh THẬT của từng cỡ nằm trong tên: 1 / 3 / 3 — không còn 2 / 2, và không còn
    // mã kỹ thuật BKTC1521SANNK1.
    expect($data['lines'][0]['name'])->toBe('BKTC 1a 30x45 - 3a 15x21 - 3a 13x18')
        ->and($data['lines'][0]['unit'])->toBe('bộ')
        ->and($data['lines'][0]['quantity'])->toBe(1)
        ->and($data['lines'][0]['unit_price'])->toBe(345000)
        ->and($data['lines'][0]['is_detail'])->toBeFalse();

    foreach ($data['lines'] as $line) {
        expect($line['quantity'] * $line['unit_price'])->toBe($line['amount']);
    }

    // Tổng tiền KHÔNG được đổi: đây chỉ là bản vá trình bày.
    expect($data['subtotal'])->toBe(345000);

    expect($html)->toContain('BKTC 1a 30x45 - 3a 15x21 - 3a 13x18')
        ->and($html)->not->toContain('BKTC1521SANNK1')
        ->and($html)->not->toContain('Thêm ảnh');
});

it('bộ khung tự chọn chỉ được kèm ghi chú chân đế, không dòng ảnh phát sinh', function () {
    $owner = createLineQuantityOwner('-bktc-chan-de');

    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'Bộ khung tự chọn: BKTC1318SANNK1 (13x18), BKTC1521SANNK1 (15x21), BKTC2030SANNK1 (20x30)',
            'base_price' => 110000,
            'quantity' => 1,
            'included_quantity' => 3,
            'uploaded_quantity' => 9,
            'extra_quantity' => 6,
            'extra_image_price' => 35000,
            'stand_price' => 20000,
            'line_total' => 385000,
            'display_size_breakdown' => [
                ['width_cm' => 13, 'height_cm' => 18, 'included_total' => 1, 'extra_quantity' => 2, 'extra_image_price' => 35000],
                ['width_cm' => 15, 'height_cm' => 21, 'included_total' => 1, 'extra_quantity' => 3, 'extra_image_price' => 40000],
                ['width_cm' => 20, 'height_cm' => 30, 'included_total' => 1, 'extra_quantity' => 1, 'extra_image_price' => 35000],
            ],
        ],
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'])->toHaveCount(2);

    // Dòng chính: 1 bộ, giá cả bộ = line_total trừ chân đế.
    expect($data['lines'][0]['name'])->toBe('BKTC 3a 13x18 - 4a 15x21 - 2a 20x30')
        ->and($data['lines'][0]['unit'])->toBe('bộ')
        ->and($data['lines'][0]['quantity'])->toBe(1)
        ->and($data['lines'][0]['unit_price'])->toBe(365000);

    // Ghi chú duy nhất được phép: chân đế.
    expect($data['lines'][1]['name'])->toBe('Thêm chân đế')
        ->and($data['lines'][1]['is_detail'])->toBeTrue()
        ->and($data['lines'][1]['quantity'])->toBe(1)
        ->and($data['lines'][1]['unit_price'])->toBe(20000);

    expect($data['subtotal'])->toBe(385000);
});

/**
 * BKTC thường tích chân nhưng bảng giá đã gồm tiền chân ⇒ `stand_price = 0` (khách chốt
 * 2026-09-13). Cờ `has_stand` chỉ để phiếu sản xuất báo xưởng lắp chân; in ra hoá đơn một
 * dòng "Thêm chân đế 0đ" là diễn giải một khoản không hề thu.
 */
it('bộ khung tự chọn tích chân mà giá đã gồm chân thì hoá đơn không có dòng chân đế 0đ', function () {
    $owner = createLineQuantityOwner('-bktc-chan-da-gom');

    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'Bộ khung tự chọn: BKTC1318SANNK1 (13x18), BKTC1521SANNK1 (15x21)',
            'base_price' => 75000,
            'quantity' => 1,
            'included_quantity' => 2,
            'uploaded_quantity' => 2,
            'extra_quantity' => 0,
            'extra_image_price' => 35000,
            'has_stand' => true,
            'stand_price' => 0,
            'line_total' => 75000,
            'display_size_breakdown' => [
                ['width_cm' => 13, 'height_cm' => 18, 'included_total' => 1, 'extra_quantity' => 0, 'extra_image_price' => 35000],
                ['width_cm' => 15, 'height_cm' => 21, 'included_total' => 1, 'extra_quantity' => 0, 'extra_image_price' => 40000],
            ],
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'])->toHaveCount(1)
        ->and($data['lines'][0]['name'])->toBe('BKTC 1a 13x18 - 1a 15x21')
        ->and($data['lines'][0]['unit_price'])->toBe(75000)
        ->and($data['subtotal'])->toBe(75000)
        ->and($html)->not->toContain('Thêm chân đế');
});

/**
 * Dòng ăn combo riêng của khách phải nói RA mã combo (khách chốt 2026-09-09).
 *
 * Không có đuôi "(TKT-01)" thì bộ ăn giá combo trông y hệt bộ tính giá thường: cùng
 * "BKTC 7a 13x18 - 2a 15x21", chỉ khác con số đơn giá. Khách gọi lên hỏi "sao bộ này
 * 250.000 mà bộ kia 320.000" là không ai tra ngược được từ tờ hoá đơn.
 *
 * Khoá luôn hai thứ dễ vỡ:
 *   1. Đơn 2 bộ vẫn in "7a 13x18" — số ảnh của MỘT bộ (`included_quantity`), không phải
 *      `included_total` = 14 đã nhân số bộ. Cột "S.L" của chính dòng này là SỐ BỘ và đơn
 *      giá là giá MỘT bộ, nên lấy số đã nhân là hoá đơn tự mâu thuẫn.
 *   2. Bộ KHÔNG khớp combo nằm cùng đơn giữ nguyên tên trần — khớp combo tính theo TỪNG
 *      dòng, một dòng ăn combo không được kéo cả đơn thành combo.
 */
it('gắn mã combo vào tên dòng BKTC đã ăn giá combo', function () {
    $owner = createLineQuantityOwner('-bktc-combo');

    $order = createLineQuantityOrder($owner, [
        // 2 bộ ăn combo TKT-1: mỗi bộ 7 ảnh 13x18 + 2 ảnh 15x21, giá chốt 250.000/bộ.
        // Shape đúng như `OrderCreationService` ghi cho dòng combo: ảnh vượt bị san phẳng
        // về 0, `included_quantity` là số ảnh MỘT bộ, `included_total` đã nhân số bộ.
        [
            'product_name' => 'Bộ khung tự chọn: BKTC1318SANNK1 (13x18), BKTC1521SANNK1 (15x21)',
            'base_price' => 250000,
            'quantity' => 2,
            'included_quantity' => 9,
            'uploaded_quantity' => 18,
            'extra_quantity' => 0,
            'line_total' => 500000,
            'frame_combo_code' => 'TKT-01',
            'frame_combo_name' => 'Combo Tết khách Kim Thành',
            'frame_combo_price' => 250000,
            'display_size_breakdown' => [
                ['width_cm' => 13, 'height_cm' => 18, 'name' => 'BKTC1318SANNK1', 'included_quantity' => 7, 'included_total' => 14, 'uploaded_quantity' => 7, 'extra_quantity' => 0, 'extra_price_total' => 0],
                ['width_cm' => 15, 'height_cm' => 21, 'name' => 'BKTC1521SANNK1', 'included_quantity' => 2, 'included_total' => 4, 'uploaded_quantity' => 2, 'extra_quantity' => 0, 'extra_price_total' => 0],
            ],
        ],
        // Bộ thứ hai KHÔNG khớp combo nào → giá BKTC thường, tên trần như cũ.
        [
            'product_name' => 'Bộ khung tự chọn: BKTC2030SANNK1 (20x30)',
            'base_price' => 120000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 3,
            'extra_quantity' => 2,
            'extra_image_price' => 35000,
            'line_total' => 190000,
            'display_size_breakdown' => [
                ['width_cm' => 20, 'height_cm' => 30, 'name' => 'BKTC2030SANNK1', 'included_total' => 1, 'uploaded_quantity' => 3, 'extra_quantity' => 2, 'extra_image_price' => 35000, 'extra_price_total' => 70000],
            ],
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceLinesFor($order);

    // Mỗi bộ đúng một dòng, không dòng phụ ảnh vượt.
    expect($data['lines'])->toHaveCount(2);

    expect($data['lines'][0]['name'])->toBe('BKTC 7a 13x18 - 2a 15x21 (TKT-01)')
        ->and($data['lines'][0]['unit'])->toBe('bộ')
        ->and($data['lines'][0]['quantity'])->toBe(2)
        ->and($data['lines'][0]['unit_price'])->toBe(250000)
        ->and($data['lines'][0]['is_detail'])->toBeFalse();

    // Dòng không combo: KHÔNG được dính đuôi combo của dòng bên cạnh.
    expect($data['lines'][1]['name'])->toBe('BKTC 3a 20x30')
        ->and($data['lines'][1]['quantity'])->toBe(1)
        ->and($data['lines'][1]['unit_price'])->toBe(190000)
        ->and($data['lines'][1]['is_detail'])->toBeFalse();

    foreach ($data['lines'] as $line) {
        expect($line['quantity'] * $line['unit_price'])->toBe($line['amount']);
    }

    expect($data['subtotal'])->toBe(690000);

    // Đuôi combo phải ra tới HTML, chỉ MÃ trần trong ngoặc và đúng một lần.
    expect(substr_count($html, '(TKT-01)'))->toBe(1)
        ->and($html)->not->toContain('tên combo');
});

it('đơn cũ thiếu included_total trong breakdown vẫn ra hoá đơn cộng đúng', function () {
    $owner = createLineQuantityOwner('-bktc-cu');

    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'BKTC-DON-CU',
            'base_price' => 90000,
            'quantity' => 1,
            'included_quantity' => 2,
            'uploaded_quantity' => 5,
            'extra_quantity' => 3,
            'extra_image_price' => 40000,
            'line_total' => 210000,
            'display_size_breakdown' => [
                ['width_cm' => 15, 'height_cm' => 21, 'extra_quantity' => 2, 'extra_image_price' => 40000],
                ['width_cm' => 20, 'height_cm' => 30, 'extra_quantity' => 1, 'extra_image_price' => 40000],
            ],
        ],
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'][0]['quantity'])->toBe(1)
        ->and($data['lines'][0]['unit_price'])->toBe(90000)
        ->and($data['lines'][0]['is_detail'])->toBeFalse();

    foreach ($data['lines'] as $line) {
        expect($line['quantity'] * $line['unit_price'])->toBe($line['amount']);
    }

    expect($data['subtotal'])->toBe(210000);
});

/**
 * Ca thật: `B15214KNK3A` (40.000, kèm 1 ảnh, ảnh vượt 40.000) + chân đế 20.000, 1 bộ 8 ảnh,
 * chiết khấu 8.300/ảnh × 8 = 66.400 ⇒ line_total 273.600.
 *
 * Chiết khấu ăn sang phụ thu tới mức KHÔNG tách dòng phụ ảnh vượt ra được nữa — nhưng phụ
 * kiện thì vẫn phải tách, và mọi dòng vẫn phải nhân đúng.
 */
it('giữ phép nhân khi chiết khấu ăn sang phụ thu và dòng có chân đế', function () {
    $owner = createLineQuantityOwner('-ck-kep');

    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'B15214KNK3A',
            'base_price' => 40000,
            'stand_price' => 20000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 8,
            'extra_quantity' => 7,
            'extra_image_price' => 40000,
            'discount_amount' => 66400,
            'line_total' => 273600,
        ],
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceLinesFor($order);

    foreach ($data['lines'] as $index => $line) {
        expect($line['quantity'] * $line['unit_price'])->toBe(
            $line['amount'],
            "Dòng #{$index}: S.L × Đơn giá phải bằng Thành tiền."
        );
        expect($line['discount'])->toBeGreaterThanOrEqual(0);
    }

    // 8 ảnh giá ròng 31.700 + chân đế 20.000 = 273.600.
    expect($data['lines'][0]['quantity'])->toBe(8)
        ->and($data['lines'][0]['unit_price'])->toBe(31700)
        ->and($data['lines'][1]['name'])->toBe('Thêm chân đế')
        ->and($data['lines'][1]['amount'])->toBe(20000);

    expect($data['subtotal'])->toBe(273600);
});

it('gộp đúng 6 chiếc khi khách gửi 3 ảnh mỗi ảnh ×2 bản — đơn 26013S', function () {
    $owner = createLineQuantityOwner('-26013s');

    // Shape của đơn #26013S sau khi vá 2026-09-03: chuyên mục copy-based, khách gửi 3 ảnh
    // và chọn ×2 bản cho mỗi ảnh ⇒ 6 bản in. `extra_quantity` nay là số BẢN vượt
    // ((3-1) ảnh × 2 bản = 4), nên hoá đơn gộp thành đúng MỘT dòng 6 chiếc.
    // Trước khi vá: extra_quantity = 2 ⇒ dòng ghi 4 chiếc và thu 64.000đ.
    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'IN2030LUAMIN - 20x30',
            'base_price' => 16000,
            'quantity' => 2,
            'included_quantity' => 1,
            'uploaded_quantity' => 3,
            'extra_quantity' => 4,
            'extra_image_price' => 16000,
            'line_total' => 96000,
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data, $response] = renderInvoiceLinesFor($order);

    $response->assertOk();

    expect($data['lines'])->toHaveCount(1);
    expect($data['lines'][0]['quantity'])->toBe(6)          // 3 ảnh × 2 bản, KHÔNG phải 4
        ->and($data['lines'][0]['unit_price'])->toBe(16000)
        ->and($data['lines'][0]['amount'])->toBe(96000)
        ->and($data['lines'][0]['name'])->toBe('IN2030LUAMIN');

    expect($data['total'])->toBe(96000);
    expect($html)->toContain('<td class="num">6</td>')->and($html)->toContain('96.000');
});

/**
 * Khách chốt 09/09/2026: "mimosa mã ap60904kvt giá 180 (tăng 5k) vậy hiển thị đơn giá là
 * 180k, không được hiện 175k".
 *
 * Ca thật `order_items#4730` (đơn 2601G9). Bản cũ in `1 × 175.000 = 185.000` — dòng KHÔNG
 * tự nhân ra được, và đơn giá là giá trước khi áp giá riêng của khách.
 */
it('in ĐƠN GIÁ SAU khi áp giá riêng của khách — kiểu tăng VND', function () {
    $owner = createLineQuantityOwner('-tang-gia');

    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => '60X90 4K Viền Trắng - 60x90',
            'base_price' => 175000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 2,
            'extra_quantity' => 1,
            'extra_image_price' => 175000,
            'discount_type' => 'add_fixed',
            'discount_value' => 5000,
            'discount_amount' => 10000,   // cột unsigned chở ĐỘ LỚN khoản CỘNG
            'line_total' => 360000,
            'display_size_breakdown' => [
                // `extra_increase_total` là phần khoản TĂNG đã ăn vào ảnh vượt. Thiếu khoá
                // này thì cả 10.000 dồn hết lên dòng chính và hoá đơn in ra hai đơn giá
                // khác nhau (185.000 và 175.000) cho cùng một mặt hàng.
                ['width_cm' => 60, 'height_cm' => 90, 'included_total' => 1, 'extra_quantity' => 1, 'extra_image_price' => 175000, 'extra_increase_total' => 5000],
            ],
        ],
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'])->toHaveCount(1)
        ->and($data['lines'][0]['name'])->toBe('60X90 4K Viền Trắng')
        ->and($data['lines'][0]['quantity'])->toBe(2)
        ->and($data['lines'][0]['unit_price'])->toBe(180000)   // KHÔNG phải 175.000
        ->and($data['lines'][0]['amount'])->toBe(360000);

    // Khoản TĂNG không bao giờ được khai ở cột chiết khấu.
    expect($data['lines'][0]['discount'])->toBe(0)
        ->and($data['discountTotal'])->toBe(0)
        ->and($data['subtotal'])->toBe(360000)
        ->and($data['total'])->toBe(360000);
});

/**
 * Hộp đựng ảnh phóng đi thành dòng phụ riêng với ĐÚNG số hộp (khách chốt 09/09/2026:
 * "Thêm hộp đựng: số lượng: 3 hộp, giá: 30.000đ/hộp" — số lượng lấy tự động, không hard-code).
 */
it('in hộp đựng ảnh phóng thành dòng phụ với đúng số hộp', function () {
    $owner = createLineQuantityOwner('-hop');

    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => '60X90 4K Viền Bạc - 60x90',
            'base_price' => 175000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 2,
            'extra_quantity' => 1,
            'extra_image_price' => 175000,
            'album_box' => true,
            'album_box_type' => 'photo',
            'box_price' => 30000,
            'box_quantity' => 2,          // 2 ảnh in ra ⇒ 2 hộp
            'line_total' => 410000,
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'])->toHaveCount(2);

    expect($data['lines'][0]['name'])->toBe('60X90 4K Viền Bạc')
        ->and($data['lines'][0]['quantity'])->toBe(2)
        ->and($data['lines'][0]['unit_price'])->toBe(175000)
        ->and($data['lines'][0]['amount'])->toBe(350000);

    expect($data['lines'][1]['name'])->toBe('Thêm hộp đựng')
        ->and($data['lines'][1]['unit'])->toBe('hộp')
        ->and($data['lines'][1]['quantity'])->toBe(2)
        ->and($data['lines'][1]['unit_price'])->toBe(30000)
        ->and($data['lines'][1]['amount'])->toBe(60000)
        ->and($data['lines'][1]['is_detail'])->toBeTrue();

    expect($data['subtotal'])->toBe(410000)->and($data['total'])->toBe(410000);
    expect($html)->toContain('Thêm hộp đựng');
});

it('đơn CŨ không có box_quantity vẫn in đúng số hộp đã thu tiền', function () {
    $owner = createLineQuantityOwner('-hop-cu');

    // Đơn trước 09/09/2026: thu MỘT hộp cho cả dòng dù in 2 ảnh. Tính lại theo luật mới sẽ
    // ra 2 hộp và hoá đơn cộng dọc không ra `line_total` — phải giữ đúng số đã thu.
    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => '60X90 4K Viền Bạc - 60x90',
            'base_price' => 175000,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 2,
            'extra_quantity' => 1,
            'extra_image_price' => 175000,
            'album_box' => true,
            'album_box_type' => 'photo',
            'box_price' => 30000,
            'box_quantity' => null,
            'line_total' => 380000,
        ],
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'][1]['name'])->toBe('Thêm hộp đựng')
        ->and($data['lines'][1]['quantity'])->toBe(1)
        ->and($data['lines'][1]['amount'])->toBe(30000);

    expect($data['subtotal'])->toBe(380000);
});

/**
 * Album: dòng chính là SỐ BỘ, tờ vượt định mức đi thành dòng phụ đếm bằng "tờ".
 */
it('album in số bộ ở dòng chính và tờ phát sinh ở dòng phụ', function () {
    $owner = createLineQuantityOwner('-album');

    $category = ProductCategory::query()->create(['code' => 'AB', 'name' => 'ALBUM', 'is_active' => true]);
    $faceType = FaceType::query()->create(['code' => 'PP', 'name' => 'PP', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->create(['code' => 'DA15', 'name' => 'Bìa Da Trơn', 'is_active' => true]);
    $frameType = FrameType::query()->create(['code' => 'DA', 'name' => 'Da', 'is_active' => true]);
    $product = Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'AB2535-10T-DA15',
        'name' => 'AB2535-10T-Da15',
        'width_cm' => 25,
        'height_cm' => 35,
        'price' => 560000,
        'quantity' => 10,
        'extra_image_price' => 45000,
        'is_active' => true,
    ]);

    $order = createLineQuantityOrder($owner, [
        [
            'product_id' => $product->id,
            'product_name' => 'AB2535-10T-Da15 - 25x35 10TỜ',
            'base_price' => 560000,
            'quantity' => 1,
            'included_quantity' => 10,
            'uploaded_quantity' => 12,
            'extra_quantity' => 2,
            'extra_image_price' => 45000,
            'line_total' => 650000,
        ],
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceLinesFor($order);

    expect($data['lines'])->toHaveCount(2);

    expect($data['lines'][0]['name'])->toBe('AB2535-10T-Da15')
        ->and($data['lines'][0]['unit'])->toBe('bộ')
        ->and($data['lines'][0]['quantity'])->toBe(1)
        ->and($data['lines'][0]['unit_price'])->toBe(560000);

    expect($data['lines'][1]['name'])->toBe('Thêm tờ album')
        ->and($data['lines'][1]['unit'])->toBe('tờ')
        ->and($data['lines'][1]['quantity'])->toBe(2)
        ->and($data['lines'][1]['unit_price'])->toBe(45000)
        ->and($data['lines'][1]['amount'])->toBe(90000);

    expect($data['subtotal'])->toBe(650000);
    expect($html)->toContain('Thêm tờ album');
});

/**
 * Gộp dòng KHÔNG được đổi chủ sở hữu của khoản tiền.
 *
 * Đơn 2601GT có HAI bộ khung tự chọn khác cỡ, mỗi bộ một chân đế. Gộp phẳng mọi dòng phụ
 * thì chân đế thành "×2" nằm dưới bộ thứ nhất, còn bộ thứ hai trông như không có chân đế.
 */
it('dòng phụ chỉ gộp trong cùng một sản phẩm — đơn 2601GT', function () {
    $owner = createLineQuantityOwner('-2601gt');

    $order = createLineQuantityOrder($owner, [
        [
            'product_name' => 'Bộ khung tự chọn: BKTC1318 (13x18), BKTC2030 (20x30)',
            'base_price' => 125000,
            'quantity' => 1,
            'included_quantity' => 2,
            'uploaded_quantity' => 4,
            'extra_quantity' => 2,
            'extra_image_price' => 35000,
            'stand_price' => 20000,
            'line_total' => 215000,
            'display_size_breakdown' => [
                ['width_cm' => 13, 'height_cm' => 18, 'included_total' => 1, 'extra_quantity' => 1, 'extra_image_price' => 35000],
                ['width_cm' => 20, 'height_cm' => 30, 'included_total' => 1, 'extra_quantity' => 1, 'extra_image_price' => 35000],
            ],
        ],
        [
            'product_name' => 'Bộ khung tự chọn: BKTC1318 (13x18), BKTC2030 (20x30)',
            'base_price' => 125000,
            'quantity' => 1,
            'included_quantity' => 2,
            'uploaded_quantity' => 6,
            'extra_quantity' => 4,
            'extra_image_price' => 35000,
            'stand_price' => 20000,
            'line_total' => 285000,
            'display_size_breakdown' => [
                ['width_cm' => 13, 'height_cm' => 18, 'included_total' => 1, 'extra_quantity' => 2, 'extra_image_price' => 35000],
                ['width_cm' => 20, 'height_cm' => 30, 'included_total' => 1, 'extra_quantity' => 2, 'extra_image_price' => 35000],
            ],
        ],
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceLinesFor($order);

    // Hai bộ khác số ảnh ⇒ tên khác nhau ⇒ KHÔNG gộp, mỗi bộ giữ chân đế của mình.
    $mainLines = array_values(array_filter($data['lines'], fn (array $l): bool => ! $l['is_detail']));
    expect($mainLines)->toHaveCount(2)
        ->and($mainLines[0]['name'])->toBe('BKTC 2a 13x18 - 2a 20x30')
        ->and($mainLines[1]['name'])->toBe('BKTC 3a 13x18 - 3a 20x30');

    $stands = array_values(array_filter($data['lines'], fn (array $l): bool => $l['name'] === 'Thêm chân đế'));
    expect($stands)->toHaveCount(2);
    foreach ($stands as $stand) {
        expect($stand['quantity'])->toBe(1)->and($stand['amount'])->toBe(20000);
    }

    foreach ($data['lines'] as $line) {
        expect($line['quantity'] * $line['unit_price'])->toBe($line['amount']);
    }

    expect($data['subtotal'])->toBe(500000);
});
