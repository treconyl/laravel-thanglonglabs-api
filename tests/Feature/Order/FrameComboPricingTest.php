<?php

/**
 * COMBO "BỘ KHUNG TỰ CHỌN" RIÊNG THEO KHÁCH (khách chốt 2026-09-09).
 *
 * Một khách có thể có nhiều combo BKTC giá trọn gói, ví dụ `BKTC-A01` =
 * 1 ảnh 20x30 + 2 ảnh 13x18 + 2 ảnh 15x21 → 180.000đ/bộ (giá thường là 200.000đ).
 *
 * Bốn bất biến được khoá ở đây, hỏng cái nào cũng là sai tiền im lặng:
 *
 *  1. KHỚP KHÍT HOẶC THÔI — thiếu, thừa, hoặc có thêm một mã ngoài combo đều huỷ combo
 *     và cả bộ quay về giá BKTC thường. Không bao giờ áp combo cho MỘT PHẦN ảnh.
 *  2. KHỚP THEO MÃ KHUNG, KHÔNG THEO CỠ — cùng cỡ khác loại khung thì giá gốc chênh thật
 *     (35x50: 150.000–190.000đ), khớp theo cỡ là mở đường lách sang khung đắt nhất.
 *  3. KHÔNG ĐỤNG BẢNG GIÁ CHUNG — cùng khách đó chọn 20x30 ở chuyên mục khác vẫn ăn
 *     giá gốc, và khách khác không thấy combo này.
 *  4. GIÁ TRỌN GÓI — không phụ thu ảnh vượt, không chiết khấu khách–sản phẩm. Phụ thu
 *     phải bị đưa về 0 TRONG `display_size_breakdown`, nếu không
 *     `SyncOrderToAccountantJob` mọc thêm dòng `PHU_THU_ANH` cho tiền đã thu trọn gói.
 *  5. CHÂN ĐẾ là ngoại lệ DUY NHẤT của (4), và lý do nằm ở chỗ hai bên tính giá khác
 *     nhau: giá combo do nhân viên khai tay, CHỈ gồm tiền khung nên bộ khớp combo tích
 *     chân là thu thêm 20.000đ (khách chốt 2026-09-10). Còn giá BKTC trong bảng giá ĐÃ
 *     GỒM tiền chân đế ⇒ bộ không khớp combo tích chân là 0đ, nhưng cờ `has_stand` vẫn
 *     GIỮ để phiếu sản xuất in "Có chân" cho xưởng lắp (khách chốt 2026-09-13).
 *
 * Kiểm THẲNG `OrderCreationService::resolveOrderItemsForPricing()` — nơi DUY NHẤT chốt
 * tiền cho cả luồng tạo đơn (khách + admin) lẫn luồng sửa đơn.
 */

use App\Models\CustomerFrameCombo;
use App\Models\CustomerProductDiscount;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Order\OrderCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function comboUser(): User
{
    return User::query()->create([
        'name' => 'Combo Owner',
        'username' => 'cbo-'.uniqid(),
        'email' => 'cbo-'.uniqid().'@example.com',
        'phone' => fake()->unique()->numerify('0931000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

function comboCategory(string $code, string $name): ProductCategory
{
    return ProductCategory::query()->create(['code' => $code, 'name' => $name, 'is_active' => true]);
}

/** Một mã khung: `quantity = 1` đúng như toàn bộ 161 mã BKTC thật trên production. */
function comboProduct(ProductCategory $category, int $width, int $height, int $price): Product
{
    // Mã danh mục phụ chạy theo BỘ ĐẾM chứ không random: `random_int()` từng
    // đụng UNIQUE `face_types.code` khi một test dựng 4 mã khung (đã dính khi chạy cả bộ
    // test ngày 09/09/2026). Bộ đếm tăng suốt tiến trình nên không lặp kể cả qua các test.
    static $seq = 0;
    $seq++;

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => 'CF'.$seq, 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'CG'.$seq, 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'CT'.$seq, 'name' => 'NK1', 'is_active' => true])->id,
        'code' => 'CBP'.$seq,
        'name' => "BKTC {$width}X{$height}",
        'width_cm' => $width,
        'height_cm' => $height,
        'price' => $price,
        'quantity' => 1,
        // Ảnh vượt cùng giá với khung — đúng nếp dữ liệu thật, và làm phép tính tay dễ đọc.
        'extra_image_price' => $price,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

/**
 * @param  array<int, array{0: Product, 1: int}>  $lines  [mã khung, số ảnh trong một bộ]
 */
function comboCreate(User $user, string $code, int $price, array $lines, bool $isActive = true): CustomerFrameCombo
{
    $combo = CustomerFrameCombo::query()->create([
        'user_id' => $user->id,
        'code' => $code,
        'name' => 'Combo '.$code,
        'price' => $price,
        'is_active' => $isActive,
    ]);

    foreach ($lines as [$product, $quantity]) {
        $combo->items()->create(['product_id' => $product->id, 'quantity' => $quantity]);
    }

    return $combo->load('items');
}

/**
 * Chốt giá MỘT dòng BKTC.
 *
 * @param  array<int, array{0: Product, 1: int}>  $slots  tối đa 3 cỡ: [mã khung, số ảnh gửi]
 * @return array<string, mixed>
 */
function comboPriceLine(User $user, array $slots, int $packageQty = 1, bool $hasStand = false): array
{
    $shots = static function (int $count, string $prefix): array {
        $images = [];
        for ($i = 1; $i <= $count; $i++) {
            $images[] = "{$prefix}-{$i}.jpg";
        }

        return $images;
    };

    $payload = [
        'product_id' => $slots[0][0]->id,
        'quantity' => $packageQty,
        'images' => $shots($slots[0][1], 'a'),
        'has_stand' => $hasStand,
    ];

    if (isset($slots[1])) {
        $payload['extra_product_id'] = $slots[1][0]->id;
        $payload['extra_images'] = $shots($slots[1][1], 'b');
    }

    if (isset($slots[2])) {
        $payload['extra_product_id_3'] = $slots[2][0]->id;
        $payload['extra_images_3'] = $shots($slots[2][1], 'c');
    }

    return app(OrderCreationService::class)->resolveOrderItemsForPricing([$payload], $user)[0];
}

/**
 * Bộ dựng chuẩn dùng lại cho gần hết các ca dưới đây.
 *
 * @return array{user: User, bktc: ProductCategory, p20: Product, p13: Product, p15: Product, combo: CustomerFrameCombo}
 */
function comboFixture(int $comboPrice = 180000): array
{
    $user = comboUser();
    $bktc = comboCategory('BKTC', 'Bộ khung tự chọn');

    $p20 = comboProduct($bktc, 20, 30, 50000);
    $p13 = comboProduct($bktc, 13, 18, 35000);
    $p15 = comboProduct($bktc, 15, 21, 40000);

    // Giá thường của bộ này: 125.000 tiền khung + 35.000 + 40.000 phụ thu = 200.000.
    $combo = comboCreate($user, 'BKTC-A01', $comboPrice, [[$p20, 1], [$p13, 2], [$p15, 2]]);

    return compact('user', 'bktc', 'p20', 'p13', 'p15', 'combo');
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. KHỚP KHÍT → áp giá combo
// ─────────────────────────────────────────────────────────────────────────────

it('khớp khít mã khung và số ảnh thì áp giá combo', function () {
    ['user' => $user, 'p20' => $p20, 'p13' => $p13, 'p15' => $p15] = comboFixture();

    $row = comboPriceLine($user, [[$p20, 1], [$p13, 2], [$p15, 2]]);

    expect($row['resolved_line_total'])->toBe(180000)
        ->and($row['resolved_base_price'])->toBe(180000)
        ->and($row['resolved_frame_combo_code'])->toBe('BKTC-A01')
        ->and($row['resolved_frame_combo_price'])->toBe(180000);
});

it('số bộ nhân lên thì giá combo nhân theo', function () {
    ['user' => $user, 'p20' => $p20, 'p13' => $p13, 'p15' => $p15] = comboFixture();

    $row = comboPriceLine($user, [[$p20, 1], [$p13, 2], [$p15, 2]], packageQty: 3);

    expect($row['resolved_line_total'])->toBe(540000);
});

it('dòng combo không còn ảnh vượt nào để kế toán dựng dòng phụ thu', function () {
    ['user' => $user, 'p20' => $p20, 'p13' => $p13, 'p15' => $p15] = comboFixture();

    $row = comboPriceLine($user, [[$p20, 1], [$p13, 2], [$p15, 2]]);

    expect($row['extra_quantity'])->toBe(0)
        ->and($row['resolved_extra_image_price'])->toBe(0)
        // 5 ảnh vẫn phải in ra đủ — xưởng đọc `included_total`, hoá đơn đọc
        // `included_total + extra_quantity` để ghi "BKTC 1a 20x30 - 2a 13x18 - 2a 15x21".
        ->and($row['included_quantity'])->toBe(5)
        ->and(array_sum(array_column($row['resolved_display_size_breakdown'], 'included_total')))->toBe(5);

    foreach ($row['resolved_display_size_breakdown'] as $size) {
        expect($size['extra_quantity'])->toBe(0)
            ->and($size['extra_price_total'])->toBe(0)
            ->and($size['extra_discount_total'])->toBe(0);
    }
});

it('bộ ăn combo vẫn thu thêm 20.000đ chân đế', function () {
    ['user' => $user, 'p20' => $p20, 'p13' => $p13, 'p15' => $p15] = comboFixture();

    $row = comboPriceLine($user, [[$p20, 1], [$p13, 2], [$p15, 2]], hasStand: true);

    // 180.000 giá combo + 20.000 chân đế. Chân đế CỘNG THÊM chứ không nằm trong giá combo
    // (khách chốt 2026-09-10, đảo lại chốt 09/09).
    expect($row['resolved_line_total'])->toBe(200000)
        ->and($row['resolved_stand_price'])->toBe(20000)
        // Xưởng đọc `has_stand` + `print_note` để biết có phải lắp chân đế.
        ->and($row['resolved_has_stand'])->toBeTrue()
        ->and($row['print_note'])->toContain('chân đế');
});

it('bộ KHÔNG khớp combo: tích chân là 0đ nhưng vẫn giữ cờ để phiếu sản xuất báo xưởng', function () {
    ['user' => $user, 'p20' => $p20, 'p13' => $p13] = comboFixture();

    // Thiếu cỡ 15x21 ⇒ không khớp combo nào ⇒ giá BKTC thường, mà giá đó đã gồm chân đế.
    $withStand = comboPriceLine($user, [[$p20, 1], [$p13, 2]], hasStand: true);
    $withoutStand = comboPriceLine($user, [[$p20, 1], [$p13, 2]]);

    expect($withStand['resolved_stand_price'])->toBe(0)
        // Tích chân KHÔNG đổi một đồng nào của dòng.
        ->and($withStand['resolved_line_total'])->toBe($withoutStand['resolved_line_total'])
        // Cờ phải còn nguyên: phiếu sản xuất (`buildItemSpecRows` bên admin) đọc đúng cờ
        // này để in "Có chân". Luật 10/09 ép nó về false là xưởng mất tin khách cần chân.
        ->and($withStand['resolved_has_stand'])->toBeTrue()
        ->and($withStand['print_note'])->toContain('Lắp chân đế (đã gồm trong giá)')
        ->and($withStand['print_note'])->not->toContain('Lắp chân đế (+');
});

it('bộ KHÔNG khớp combo mà khách không tích thì không có chân đế nào', function () {
    ['user' => $user, 'p20' => $p20, 'p13' => $p13] = comboFixture();

    $row = comboPriceLine($user, [[$p20, 1], [$p13, 2]]);

    expect($row['resolved_has_stand'])->toBeFalse()
        ->and($row['resolved_stand_price'])->toBe(0)
        // Không có phụ kiện nào ⇒ engine không nối gì vào ghi chú, khoá còn không tồn tại.
        ->and((string) ($row['print_note'] ?? ''))->not->toContain('chân đế');
});

it('chiết khấu khách–sản phẩm không cộng dồn lên giá combo', function () {
    ['user' => $user, 'p20' => $p20, 'p13' => $p13, 'p15' => $p15] = comboFixture();

    CustomerProductDiscount::query()->create([
        'user_id' => $user->id,
        'product_id' => $p20->id,
        'discount_type' => CustomerProductDiscount::TYPE_PERCENT,
        'discount_value' => 20,
    ]);

    $row = comboPriceLine($user, [[$p20, 1], [$p13, 2], [$p15, 2]]);

    expect($row['resolved_line_total'])->toBe(180000)
        ->and($row['resolved_discount_amount'])->toBe(0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. KHÔNG KHỚP → giá BKTC thường, KHÔNG ghép từng phần
// ─────────────────────────────────────────────────────────────────────────────

it('thiếu một ảnh thì không áp combo, tính giá BKTC thường', function () {
    ['user' => $user, 'p20' => $p20, 'p13' => $p13, 'p15' => $p15] = comboFixture();

    // 1 + 2 + 1 ảnh: khung 125.000 + một ảnh vượt 13x18 (35.000) = 160.000.
    $row = comboPriceLine($user, [[$p20, 1], [$p13, 2], [$p15, 1]]);

    expect($row['resolved_frame_combo_code'])->toBeNull()
        ->and($row['resolved_line_total'])->toBe(160000);
});

it('thừa một ảnh thì không áp combo, tính giá BKTC thường', function () {
    ['user' => $user, 'p20' => $p20, 'p13' => $p13, 'p15' => $p15] = comboFixture();

    // 1 + 3 + 2 ảnh: khung 125.000 + 2×35.000 + 1×40.000 = 235.000.
    $row = comboPriceLine($user, [[$p20, 1], [$p13, 3], [$p15, 2]]);

    expect($row['resolved_frame_combo_code'])->toBeNull()
        ->and($row['resolved_line_total'])->toBe(235000);
});

it('có thêm một cỡ ngoài combo thì huỷ combo cho CẢ bộ, không tính combo cho phần khớp', function () {
    ['user' => $user, 'bktc' => $bktc, 'p20' => $p20, 'p13' => $p13] = comboFixture();

    // Combo 3 mã, nhưng bộ này chỉ có 2 mã của combo cộng thêm một mã lạ.
    $p25 = comboProduct($bktc, 25, 38, 100000);
    $row = comboPriceLine($user, [[$p20, 1], [$p13, 2], [$p25, 1]]);

    // Khung 50.000 + 35.000 + 100.000 = 185.000, cộng một ảnh vượt 13x18 = 220.000.
    // Nếu ai đó cho phép ghép từng phần, con số này sẽ tụt về quanh mức giá combo.
    expect($row['resolved_frame_combo_code'])->toBeNull()
        ->and($row['resolved_line_total'])->toBe(220000);
});

it('đúng cỡ nhưng khác mã khung thì không áp combo', function () {
    ['user' => $user, 'bktc' => $bktc, 'p13' => $p13, 'p15' => $p15] = comboFixture();

    // Cùng cỡ 20x30 nhưng là loại khung khác, giá gốc 60.000 thay vì 50.000.
    $p20Khac = comboProduct($bktc, 20, 30, 60000);
    $row = comboPriceLine($user, [[$p20Khac, 1], [$p13, 2], [$p15, 2]]);

    expect($row['resolved_frame_combo_code'])->toBeNull()
        ->and($row['resolved_line_total'])->toBe(210000);
});

it('combo đang tắt thì không được áp', function () {
    $user = comboUser();
    $bktc = comboCategory('BKTC', 'Bộ khung tự chọn');
    $p20 = comboProduct($bktc, 20, 30, 50000);
    $p13 = comboProduct($bktc, 13, 18, 35000);

    comboCreate($user, 'BKTC-OFF', 10000, [[$p20, 1], [$p13, 2]], isActive: false);

    $row = comboPriceLine($user, [[$p20, 1], [$p13, 2]]);

    expect($row['resolved_frame_combo_code'])->toBeNull()
        ->and($row['resolved_line_total'])->toBe(120000);
});

it('combo của khách này không áp cho khách khác', function () {
    ['p20' => $p20, 'p13' => $p13, 'p15' => $p15] = comboFixture();

    $khachKhac = comboUser();
    $row = comboPriceLine($khachKhac, [[$p20, 1], [$p13, 2], [$p15, 2]]);

    expect($row['resolved_frame_combo_code'])->toBeNull()
        ->and($row['resolved_line_total'])->toBe(200000);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. KHÔNG ĐỤNG BẢNG GIÁ CHUNG
// ─────────────────────────────────────────────────────────────────────────────

it('cùng khách đó chọn 20x30 ở chuyên mục khác vẫn ăn giá gốc', function () {
    ['user' => $user] = comboFixture();

    $printCategory = comboCategory('PRINT', 'In ảnh');
    $anh20x30 = comboProduct($printCategory, 20, 30, 50000);

    $row = comboPriceLine($user, [[$anh20x30, 1]]);

    expect($row['resolved_frame_combo_code'])->toBeNull()
        ->and($row['resolved_line_total'])->toBe(50000);
});

it('đơn BKTC của khách chưa có combo nào chạy y như trước', function () {
    $user = comboUser();
    $bktc = comboCategory('BKTC', 'Bộ khung tự chọn');
    $p20 = comboProduct($bktc, 20, 30, 50000);
    $p13 = comboProduct($bktc, 13, 18, 35000);

    // 2 bộ, mỗi bộ 1 ảnh 20x30 + 3 ảnh 13x18.
    // Khung (50.000 + 35.000) × 2 bộ = 170.000; 13x18 kèm 1×2 bộ = 2 ⇒ vượt 1 ảnh × 35.000.
    $row = comboPriceLine($user, [[$p20, 1], [$p13, 3]], packageQty: 2);

    expect($row['resolved_frame_combo_id'])->toBeNull()
        ->and($row['resolved_line_total'])->toBe(205000)
        ->and($row['extra_quantity'])->toBe(1);
});
