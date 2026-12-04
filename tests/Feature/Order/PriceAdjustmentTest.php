<?php

/**
 * TĂNG / GIẢM GIÁ TRỊ theo cặp khách ↔ sản phẩm (khách chốt 2026-09-05).
 *
 * Bốn kiểu: `percent` (Giảm %), `fixed` (Giảm VND), `add_percent` (Tăng %),
 * `add_fixed` (Tăng giá trị VND).
 *
 * Ba luật số lượng được khoá ở đây:
 *
 *  1. SẢN PHẨM THƯỜNG — điều chỉnh tính trên SỐ LƯỢNG THỰC TẾ, gồm cả phần vượt định
 *     mức. Ca chuẩn: 3 ảnh × 2 bản = 6 ảnh ⇒ áp trên 6, không phải 4.
 *
 *  2. ALBUM và BỘ KHUNG T — điều chỉnh VND áp ĐÚNG MỘT LẦN theo MÃ CHUẨN
 *     (`Album 10 tờ`, một bộ khung T), KHÔNG nhân số tờ/số ảnh trong bộ.
 *
 *  3. PHẦN VƯỢT của Album/Bộ T — chỉ tính giá phát sinh đã cấu hình, KHÔNG dính
 *     điều chỉnh nào.
 *
 * Kiểm THẲNG `OrderCreationService::resolveOrderItemsForPricing()` — nơi DUY NHẤT chốt
 * tiền cho cả luồng tạo đơn (khách + admin) lẫn luồng sửa đơn.
 */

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

function adjUser(): User
{
    return User::query()->create([
        'name' => 'Adj Owner',
        'username' => 'adj-'.uniqid(),
        'email' => 'adj-'.uniqid().'@example.com',
        'phone' => fake()->unique()->numerify('0921000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

function adjProduct(
    string $categoryName,
    int $price,
    int $includedQty,
    int $extraPrice,
): Product {
    // Mã danh mục phụ chạy theo BỘ ĐẾM chứ không random: `random_int(1000, 9999)` chỉ có
    // 9000 giá trị, mà test 'ĐƠN NHIỀU SẢN PHẨM' dựng 3 sản phẩm trong CÙNG một test ⇒ đã
    // vỡ UNIQUE `frame_groups.code` khi chạy cả bộ test ngày 10/09/2026 (chạy riêng file
    // này thì xanh, nên rất dễ tưởng do test khác). Bộ đếm tăng suốt tiến trình, trùng là
    // không thể.
    static $seq = 0;
    $seq++;

    $category = ProductCategory::query()->create([
        'code' => 'ADJ'.$seq,
        'name' => $categoryName,
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => 'ADJF'.$seq, 'name' => '4K', 'is_active' => true])->id,
        // Tên nhóm khung KHÔNG chứa 'dán logo'/'da trơn' ⇒ album vẫn cần ảnh bìa
        // ⇒ `$allowance = 1`. Đổi tên này là đổi số tờ kèm của mọi ca album bên dưới.
        'frame_group_id' => FrameGroup::query()->create(['code' => 'ADJG'.$seq, 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'ADJT'.$seq, 'name' => 'Khong khung', 'is_active' => true])->id,
        'code' => 'ADJP'.$seq,
        'name' => $categoryName.' test',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => $price,
        'quantity' => $includedQty,
        'extra_image_price' => $extraPrice,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

function adjSet(User $user, Product $product, string $type, int $value): void
{
    CustomerProductDiscount::query()->updateOrCreate(
        ['user_id' => $user->id, 'product_id' => $product->id],
        ['discount_type' => $type, 'discount_value' => $value],
    );
}

/** @return array<string, mixed> dòng đã chốt giá */
function adjPrice(User $user, Product $product, int $packageQty, int $uploaded): array
{
    $images = [];
    for ($i = 1; $i <= $uploaded; $i++) {
        $images[] = "anh-{$i}.jpg";
    }

    return app(OrderCreationService::class)->resolveOrderItemsForPricing([[
        'product_id' => $product->id,
        'quantity' => $packageQty,
        'images' => $images,
    ]], $user)[0];
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. SẢN PHẨM THƯỜNG — theo số lượng thực tế, gồm cả phần vượt
// ─────────────────────────────────────────────────────────────────────────────

it('sản phẩm thường trong định mức: 4 kiểu điều chỉnh ra đúng tiền', function () {
    $user = adjUser();
    // Giá bộ 100.000, kèm 5 ảnh, ảnh vượt 20.000.
    $product = adjProduct('Ảnh Thường', 100000, 5, 20000);

    // Không cấu hình gì → nguyên giá.
    expect((int) adjPrice($user, $product, 1, 5)['resolved_line_total'])->toBe(100000);

    // Giảm VND 1.000/ảnh × 5 ảnh in ra = 5.000
    adjSet($user, $product, 'fixed', 1000);
    expect((int) adjPrice($user, $product, 1, 5)['resolved_line_total'])->toBe(95000);

    // Tăng VND 1.000/ảnh × 5 = 5.000
    adjSet($user, $product, 'add_fixed', 1000);
    expect((int) adjPrice($user, $product, 1, 5)['resolved_line_total'])->toBe(105000);

    // Giảm 10% trên giá bộ
    adjSet($user, $product, 'percent', 10);
    expect((int) adjPrice($user, $product, 1, 5)['resolved_line_total'])->toBe(90000);

    // Tăng 10%
    adjSet($user, $product, 'add_percent', 10);
    expect((int) adjPrice($user, $product, 1, 5)['resolved_line_total'])->toBe(110000);
});

it('sản phẩm thường VƯỢT định mức: điều chỉnh ăn cả phần vượt', function () {
    $user = adjUser();
    // Cần chuyên mục KHÔNG copy-based và KHÔNG bán theo bộ: mọi chuyên mục ảnh nay đều
    // copy-based (`ProductCategory::isCopyBasedName()`), Album/Bộ khung T thì bán theo bộ.
    $product = adjProduct('Khung lẻ', 100000, 5, 20000);

    // 2 bộ (kèm 10 ảnh) + upload 12 ⇒ 2 ảnh vượt.
    // Gốc: 2×100.000 + 2×20.000 = 240.000
    expect((int) adjPrice($user, $product, 2, 12)['resolved_line_total'])->toBe(240000);

    // Giảm VND 1.000: tiền hàng 1.000×5×2 = 10.000; vượt 1.000×2 = 2.000 ⇒ 12.000
    adjSet($user, $product, 'fixed', 1000);
    $row = adjPrice($user, $product, 2, 12);
    expect((int) $row['resolved_line_total'])->toBe(228000)
        ->and((int) $row['resolved_discount_amount'])->toBe(12000);

    // Tăng VND 1.000: đối xứng ⇒ +12.000
    adjSet($user, $product, 'add_fixed', 1000);
    $row = adjPrice($user, $product, 2, 12);
    expect((int) $row['resolved_line_total'])->toBe(252000)
        ->and((int) $row['resolved_discount_amount'])->toBe(12000);

    // Tăng 10%: 10% giá bộ ×2 = 20.000; 10% ảnh vượt ×2 = 4.000
    adjSet($user, $product, 'add_percent', 10);
    expect((int) adjPrice($user, $product, 2, 12)['resolved_line_total'])->toBe(264000);
});

it('COPY-BASED: 3 ảnh × 2 bản = 6 bản — điều chỉnh áp trên 6, không phải 4', function () {
    $user = adjUser();
    // Ảnh Phóng: `quantity` là SỐ BẢN in cho MỖI ảnh; price == extra_image_price.
    $product = adjProduct('Ảnh Phóng', 16000, 1, 16000);

    // Gốc: 6 bản × 16.000 = 96.000 (bản vá 2026-09-03 phải còn nguyên)
    $row = adjPrice($user, $product, 2, 3);
    expect((int) $row['extra_quantity'])->toBe(4)
        ->and((int) $row['resolved_line_total'])->toBe(96000);

    // Giảm VND 1.000 ⇒ 6 × 1.000 = 6.000
    adjSet($user, $product, 'fixed', 1000);
    $row = adjPrice($user, $product, 2, 3);
    expect((int) $row['resolved_discount_amount'])->toBe(6000)
        ->and((int) $row['resolved_line_total'])->toBe(90000);

    // Tăng VND 1.000 ⇒ +6.000 (KHÔNG phải 4.000)
    adjSet($user, $product, 'add_fixed', 1000);
    $row = adjPrice($user, $product, 2, 3);
    expect((int) $row['resolved_discount_amount'])->toBe(6000)
        ->and((int) $row['resolved_line_total'])->toBe(102000);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. ALBUM — điều chỉnh VND 1 lần theo mã chuẩn, phần vượt không dính
// ─────────────────────────────────────────────────────────────────────────────

it('ALBUM 10 tờ + 2 tờ vượt: giảm VND áp 1 LẦN theo mã chuẩn, tờ vượt chỉ tính giá phát sinh', function () {
    $user = adjUser();
    // Album 10 tờ, giá bộ 1.000.000, tờ phát sinh 50.000.
    $product = adjProduct('Album', 1000000, 10, 50000);

    // Album cần ảnh bìa ⇒ kèm 10 tờ + 1 bìa = 11 ảnh. Upload 13 ⇒ 2 tờ vượt.
    $row = adjPrice($user, $product, 1, 13);
    expect((int) $row['extra_quantity'])->toBe(2)
        ->and((int) $row['resolved_line_total'])->toBe(1000000 + 2 * 50000);

    adjSet($user, $product, 'fixed', 5000);
    $row = adjPrice($user, $product, 1, 13);

    // MỘT LẦN 5.000 cho mã chuẩn — KHÔNG phải 5.000 × 11 tờ = 55.000,
    // và 2 tờ vượt KHÔNG bị giảm thêm đồng nào.
    expect((int) $row['resolved_discount_amount'])->toBe(5000)
        ->and((int) $row['resolved_line_total'])->toBe(1000000 - 5000 + 2 * 50000);
});

it('ALBUM: tăng VND cũng 1 lần theo mã chuẩn', function () {
    $user = adjUser();
    $product = adjProduct('Album', 1000000, 10, 50000);

    adjSet($user, $product, 'add_fixed', 5000);
    $row = adjPrice($user, $product, 1, 13);

    expect((int) $row['resolved_discount_amount'])->toBe(5000)
        ->and((int) $row['resolved_line_total'])->toBe(1000000 + 5000 + 2 * 50000);
});

it('ALBUM: % áp trên giá mã chuẩn, KHÔNG áp lên tờ vượt', function () {
    $user = adjUser();
    $product = adjProduct('Album', 1000000, 10, 50000);

    adjSet($user, $product, 'percent', 10);
    $row = adjPrice($user, $product, 1, 13);
    expect((int) $row['resolved_line_total'])->toBe(900000 + 2 * 50000);

    adjSet($user, $product, 'add_percent', 10);
    $row = adjPrice($user, $product, 1, 13);
    expect((int) $row['resolved_line_total'])->toBe(1100000 + 2 * 50000);
});

it('ALBUM 15 tờ và 20 tờ: cùng luật, điều chỉnh không phụ thuộc số tờ của gói', function () {
    $user = adjUser();

    foreach ([15, 20] as $sheets) {
        $product = adjProduct('Album', 1000000, $sheets, 50000);
        adjSet($user, $product, 'fixed', 5000);

        // Đúng định mức: kèm $sheets tờ + 1 bìa, không có tờ vượt.
        $row = adjPrice($user, $product, 1, $sheets + 1);

        expect((int) $row['extra_quantity'])->toBe(0)
            ->and((int) $row['resolved_discount_amount'])->toBe(5000)
            ->and((int) $row['resolved_line_total'])->toBe(995000);
    }
});

it('ALBUM đặt 2 bộ: điều chỉnh 1 lần cho MỖI bộ, vẫn không nhân số tờ', function () {
    $user = adjUser();
    $product = adjProduct('Album', 1000000, 10, 50000);
    adjSet($user, $product, 'add_fixed', 5000);

    // 2 bộ ⇒ kèm 2×11 = 22 ảnh; upload đúng 22 ⇒ không vượt.
    $row = adjPrice($user, $product, 2, 22);

    expect((int) $row['extra_quantity'])->toBe(0)
        ->and((int) $row['resolved_discount_amount'])->toBe(10000)
        ->and((int) $row['resolved_line_total'])->toBe(2 * 1000000 + 10000);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. BỘ KHUNG T — cùng luật ngoại lệ với Album
// ─────────────────────────────────────────────────────────────────────────────

it('BỘ KHUNG T đúng định mức: điều chỉnh VND 1 lần theo mã bộ chuẩn', function () {
    $user = adjUser();
    // Bộ khung T: giá bộ 800.000, kèm 5 ảnh, ảnh phát sinh 60.000.
    $product = adjProduct('Bộ khung T', 800000, 5, 60000);

    adjSet($user, $product, 'fixed', 10000);
    $row = adjPrice($user, $product, 1, 5);

    expect((int) $row['extra_quantity'])->toBe(0)
        ->and((int) $row['resolved_discount_amount'])->toBe(10000)
        ->and((int) $row['resolved_line_total'])->toBe(790000);
});

it('BỘ KHUNG T vượt 1 / 2 / 3 ảnh: phần vượt = giá phát sinh × số ảnh vượt, KHÔNG dính điều chỉnh', function () {
    $user = adjUser();
    $product = adjProduct('Bộ khung T', 800000, 5, 60000);
    adjSet($user, $product, 'fixed', 10000);

    foreach ([1, 2, 3] as $over) {
        $row = adjPrice($user, $product, 1, 5 + $over);

        expect((int) $row['extra_quantity'])->toBe($over)
            // Điều chỉnh vẫn đúng 10.000 dù vượt bao nhiêu ảnh.
            ->and((int) $row['resolved_discount_amount'])->toBe(10000)
            ->and((int) $row['resolved_line_total'])->toBe(800000 - 10000 + $over * 60000);
    }
});

it('BỘ KHUNG T: tăng VND và tăng % đều theo mã bộ chuẩn', function () {
    $user = adjUser();
    $product = adjProduct('Bộ khung T', 800000, 5, 60000);

    adjSet($user, $product, 'add_fixed', 10000);
    expect((int) adjPrice($user, $product, 1, 7)['resolved_line_total'])
        ->toBe(800000 + 10000 + 2 * 60000);

    adjSet($user, $product, 'add_percent', 10);
    expect((int) adjPrice($user, $product, 1, 7)['resolved_line_total'])
        ->toBe(880000 + 2 * 60000);
});

it('BKTC "bộ khung tự chọn" KHÔNG phải Bộ khung T — giữ luật sản phẩm thường', function () {
    $user = adjUser();
    // Chuyên mục khác hẳn; khách không nêu nên cố ý không đưa vào ngoại lệ.
    $product = adjProduct('Bộ khung tự chọn', 100000, 5, 20000);

    adjSet($user, $product, 'fixed', 1000);
    // Theo luật thường: 1.000 × 5 ảnh kèm × 1 bộ = 5.000 (không phải 1.000).
    expect((int) adjPrice($user, $product, 1, 5)['resolved_discount_amount'])->toBe(5000);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Bất biến chung
// ─────────────────────────────────────────────────────────────────────────────

it('giảm VND không bao giờ đẩy dòng hàng xuống âm', function () {
    $user = adjUser();
    $product = adjProduct('Ảnh Thường', 100000, 5, 20000);

    adjSet($user, $product, 'fixed', 999999);
    $row = adjPrice($user, $product, 1, 5);

    expect((int) $row['resolved_line_total'])->toBe(0)
        ->and((int) $row['resolved_discount_amount'])->toBeLessThanOrEqual(100000);
});

it('ĐƠN NHIỀU SẢN PHẨM: mỗi dòng ăn đúng luật của loại mình', function () {
    $user = adjUser();

    $normal = adjProduct('Ảnh Thường', 100000, 5, 20000);
    $album = adjProduct('Album', 1000000, 10, 50000);
    $frameT = adjProduct('Bộ khung T', 800000, 5, 60000);

    adjSet($user, $normal, 'fixed', 1000);      // giảm — theo số lượng thực tế
    adjSet($user, $album, 'add_fixed', 5000);   // tăng — 1 lần theo mã chuẩn
    adjSet($user, $frameT, 'percent', 10);      // giảm % — theo mã bộ chuẩn

    $rows = app(OrderCreationService::class)->resolveOrderItemsForPricing([
        ['product_id' => $normal->id, 'quantity' => 1, 'images' => ['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg', 'e.jpg']],
        ['product_id' => $album->id, 'quantity' => 1, 'images' => array_map(fn ($i) => "al-{$i}.jpg", range(1, 13))],
        ['product_id' => $frameT->id, 'quantity' => 1, 'images' => array_map(fn ($i) => "ft-{$i}.jpg", range(1, 7))],
    ], $user);

    expect((int) $rows[0]['resolved_line_total'])->toBe(95000)
        ->and((int) $rows[1]['resolved_line_total'])->toBe(1000000 + 5000 + 2 * 50000)
        ->and((int) $rows[2]['resolved_line_total'])->toBe(720000 + 2 * 60000);
});

it('kiểu TĂNG không bị hàm chiết khấu hiểu nhầm thành khoản trừ', function () {
    $increase = new CustomerProductDiscount(['discount_type' => 'add_fixed', 'discount_value' => 5000]);
    $decrease = new CustomerProductDiscount(['discount_type' => 'fixed', 'discount_value' => 5000]);

    // Bảo hiểm cho mọi nơi hạ nguồn còn gọi `calculateDiscountAmount()` rồi TRỪ thẳng.
    expect($increase->calculateDiscountAmount(100000))->toBe(0)
        ->and($increase->calculateIncreaseAmount(100000))->toBe(5000)
        ->and($decrease->calculateIncreaseAmount(100000))->toBe(0)
        ->and($decrease->calculateDiscountAmount(100000))->toBe(5000);
});
