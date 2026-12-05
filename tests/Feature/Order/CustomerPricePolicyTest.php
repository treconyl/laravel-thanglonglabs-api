<?php

/**
 * CHÍNH SÁCH KHÁCH HÀNG — % ĐIỀU CHỈNH GIÁ (khách chốt 13/09/2026).
 *
 * Giá khách = giá website × (100 + %) / 100. Năm điều được khoá ở đây:
 *
 *  1. KHÔNG sửa bảng giá gốc — chỉ đơn của khách được cấu hình mới đổi giá (quy tắc 1).
 *  2. Điều chỉnh áp lên TỪNG ĐƠN GIÁ lấy từ bảng giá (giá bộ, giá ảnh vượt, chân đế, hộp,
 *     lót) TRƯỚC mọi phép tính khác ⇒ "+20%" cho kết quả Y HỆT một bảng giá cao hơn 20%,
 *     kể cả khi khách còn chiết khấu theo sản phẩm.
 *  3. Giá COMBO riêng của khách không điều chỉnh — đó là giá thoả thuận riêng, không phải
 *     giá web.
 *  4. Chính sách chép lên ĐƠN lúc đặt; tính lại đơn cũ (admin sửa đơn, khách sửa ảnh) dùng
 *     bản chép đó, không đọc lại hồ sơ khách (quy tắc 4).
 *  5. Nhân viên của shop đặt đơn ⇒ đơn ăn chính sách của CHỦ shop.
 */

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Jobs\PrintOrderReceiptJob;
use App\Models\Address;
use App\Models\CustomerFrameCombo;
use App\Models\CustomerProductDiscount;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use App\Services\Order\OrderCreationService;
use App\Support\CustomerPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Khách (chủ shop) mang % điều chỉnh giá; truyền `$owner` để dựng tài khoản phụ của shop đó. */
function cpolUser(string $suffix, float $percent = 0, ?User $owner = null): User
{
    $user = User::query()->create([
        'parent_user_id' => $owner?->id,
        'name' => 'Cpol '.$suffix,
        'shop_name' => $owner ? null : 'Shop cpol '.$suffix,
        'username' => 'cpol-'.$suffix,
        'email' => 'cpol-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0961000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    // Hai cột chính sách CỐ Ý không fillable.
    $user->forceFill(['price_adjustment' => $percent])->save();

    return $user->fresh();
}

function cpolAddress(User $owner): void
{
    Address::query()->create([
        'user_id' => $owner->id,
        'name' => $owner->shop_name ?? $owner->name,
        'phone' => '0900000001',
        'address_type' => 'company',
        'address_line' => '12 Nguyen Hue',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700000',
        'is_default' => true,
    ]);
}

/**
 * Mã hàng. Chuyên mục mặc định có TÊN TRUNG TÍNH (không phải album / ảnh phóng / bộ khung /
 * in theo bản) để không dính nhánh tính giá đặc biệt nào. Mã danh mục phụ chạy theo bộ đếm
 * — `random_int()` từng đụng UNIQUE `face_types.code` (xem FrameComboPricingTest).
 */
function cpolProduct(
    int $price,
    int $includedQty = 1,
    int $extraPrice = 0,
    ?ProductCategory $category = null,
    int $width = 20,
    int $height = 30,
): Product {
    static $seq = 0;
    $seq++;

    $category ??= ProductCategory::query()->create([
        'code' => 'CPOL'.$seq,
        'name' => 'Hang test chinh sach '.$seq,
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => 'PF'.$seq, 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'PG'.$seq, 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'PT'.$seq, 'name' => 'NK1', 'is_active' => true])->id,
        'code' => 'CPOLP'.$seq,
        'name' => "San pham chinh sach {$width}X{$height}",
        'width_cm' => $width,
        'height_cm' => $height,
        'price' => $price,
        'quantity' => $includedQty,
        'extra_image_price' => $extraPrice,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

/**
 * Chốt giá MỘT dòng qua đúng engine thật. `$percent` = null ⇒ đọc chính sách hiện tại của
 * khách (đường đặt đơn MỚI); truyền số ⇒ đường tính lại đơn đã có.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function cpolPrice(User $customer, Product $product, int $uploaded, ?float $percent = null, array $extra = []): array
{
    $images = [];
    for ($i = 1; $i <= $uploaded; $i++) {
        $images[] = "cpol-{$i}.jpg";
    }

    return app(OrderCreationService::class)->resolveOrderItemsForPricing([array_merge([
        'product_id' => $product->id,
        'quantity' => 1,
        'images' => $images,
    ], $extra)], $customer, $percent)[0];
}

/**
 * Bộ BKTC giống FrameComboPricingTest: giá thường 125.000 tiền khung + 35.000 + 40.000
 * phụ thu = 200.000; combo riêng của khách 180.000.
 *
 * @return array{customer: User, p20: Product, p13: Product, p15: Product}
 */
function cpolComboFixture(float $percent): array
{
    $customer = cpolUser('combo', $percent);
    $bktc = ProductCategory::query()->create(['code' => 'BKTC', 'name' => 'Bộ khung tự chọn', 'is_active' => true]);

    $p20 = cpolProduct(50000, 1, 50000, $bktc, 20, 30);
    $p13 = cpolProduct(35000, 1, 35000, $bktc, 13, 18);
    $p15 = cpolProduct(40000, 1, 40000, $bktc, 15, 21);

    $combo = CustomerFrameCombo::query()->create([
        'user_id' => $customer->id,
        'code' => 'BKTC-CP1',
        'name' => 'Combo chinh sach',
        'price' => 180000,
        'is_active' => true,
    ]);

    foreach ([[$p20, 1], [$p13, 2], [$p15, 2]] as [$product, $quantity]) {
        $combo->items()->create(['product_id' => $product->id, 'quantity' => $quantity]);
    }

    return compact('customer', 'p20', 'p13', 'p15');
}

/**
 * Chốt giá MỘT dòng BKTC (tối đa 3 cỡ).
 *
 * @param  array<int, array{0: Product, 1: int}>  $slots  [mã khung, số ảnh gửi]
 * @return array<string, mixed>
 */
function cpolComboLine(User $customer, array $slots, bool $hasStand = false, ?float $percent = null): array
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
        'quantity' => 1,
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

    return app(OrderCreationService::class)->resolveOrderItemsForPricing([$payload], $customer, $percent)[0];
}

/** Nhân sự có quyền `update-order` (đúng cấu hình production). */
function cpolAdmin(): User
{
    $admin = User::query()->create([
        'name' => 'Admin cpol',
        'username' => 'cpol-admin',
        'email' => 'cpol-admin@example.com',
        'phone' => fake()->unique()->numerify('0962000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);

    $permission = Permission::query()->firstOrCreate(['key' => 'update-order'], ['name' => 'Sửa đơn hàng']);
    $role = Role::query()->create(['name' => 'Admin cpol', 'description' => 'test']);
    $role->permissions()->attach($permission->id);
    $admin->roles()->attach($role->id);

    return $admin->fresh();
}

/** Ảnh phải TỒN TẠI trên đĩa public và nằm dưới `/storage/`. */
function cpolImage(User $owner, string $name): string
{
    $path = $owner->draftFolder().'/uploads/'.$name;
    Storage::disk('public')->put($path, 'x');

    return '/storage/'.$path;
}

/**
 * Đơn một dòng, 1 ảnh, dựng thẳng với % chép trên đơn = `$snapshot` (đơn đặt lúc khách còn
 * chính sách đó).
 */
function cpolSnapshotOrder(User $owner, Product $product, float $snapshot, string $status, string $image): Order
{
    $base = CustomerPolicy::adjustPrice((int) $product->price, $snapshot);

    $order = Order::query()->create([
        'code' => 'CP'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
        'user_id' => $owner->id,
        'status' => $status,
        'total_amount' => $base,
        'rush' => false,
        'rush_surcharge' => 0,
        'price_adjustment_applied' => $snapshot,
    ]);

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'base_price' => $base,
        'quantity' => 1,
        'included_quantity' => 1,
        'uploaded_quantity' => 1,
        'extra_quantity' => 0,
        'extra_image_price' => CustomerPolicy::adjustPrice((int) $product->extra_image_price, $snapshot),
        'line_total' => $base,
        'images' => [$image],
    ]);

    return $order->fresh();
}

/** @return array<string, mixed> */
function cpolOrderPayload(Product $product, string $image): array
{
    return [
        'delivery_name' => 'Giao Studio',
        'delivery_phone' => '0900000001',
        'delivery_address' => '12 Nguyen Hue, Ho Chi Minh',
        'couple_name' => 'Chu re & Co dau',
        'bride_name' => 'Co dau',
        'groom_name' => 'Chu re',
        'items' => [[
            'product_id' => $product->id,
            'quantity' => 1,
            'images' => [$image],
        ]],
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Phép tính
// ─────────────────────────────────────────────────────────────────────────────

it('adjustPrice làm tròn nửa lên tới từng đồng', function () {
    expect(CustomerPolicy::adjustPrice(100000, 20))->toBe(120000)
        ->and(CustomerPolicy::adjustPrice(20000, 20))->toBe(24000)
        ->and(CustomerPolicy::adjustPrice(12345, 10))->toBe(13580)
        ->and(CustomerPolicy::adjustPrice(100000, 7.15))->toBe(107150)
        ->and(CustomerPolicy::adjustPrice(33333, 33.33))->toBe(44443)
        ->and(CustomerPolicy::adjustPrice(50000, 0))->toBe(50000)
        ->and(CustomerPolicy::adjustPrice(0, 20))->toBe(0);
});

it('normalizePercent kẹp về 0..100 và coi rác là 0', function () {
    expect(CustomerPolicy::normalizePercent(-5))->toBe(0.0)
        ->and(CustomerPolicy::normalizePercent(150))->toBe(100.0)
        ->and(CustomerPolicy::normalizePercent(null))->toBe(0.0)
        ->and(CustomerPolicy::normalizePercent('abc'))->toBe(0.0)
        ->and(CustomerPolicy::normalizePercent('20.00'))->toBe(20.0)
        ->and(CustomerPolicy::normalizePercent(12.5))->toBe(12.5)
        // % âm không bao giờ thành giảm giá — giảm giá có đường riêng (chiết khấu theo sản phẩm).
        ->and(CustomerPolicy::adjustPrice(100000, -5))->toBe(100000);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Engine giá
// ─────────────────────────────────────────────────────────────────────────────

it('khách 0% (mặc định) giữ nguyên giá website', function () {
    $customer = cpolUser('khong');
    $product = cpolProduct(100000, 5, 20000);

    $row = cpolPrice($customer, $product, 7);

    // 1 bộ 100.000 (gồm 5 ảnh) + 2 ảnh vượt × 20.000.
    expect($row['resolved_base_price'])->toBe(100000)
        ->and($row['resolved_extra_image_price'])->toBe(20000)
        ->and($row['resolved_line_total'])->toBe(140000);
});

it('khách +20%: giá bộ và giá ảnh vượt đều ×1,2 — bảng giá gốc giữ nguyên', function () {
    $customer = cpolUser('haimuoi', 20);
    $product = cpolProduct(100000, 5, 20000);

    $row = cpolPrice($customer, $product, 7);

    // 120.000 + 2 × 24.000.
    expect($row['resolved_base_price'])->toBe(120000)
        ->and($row['resolved_extra_image_price'])->toBe(24000)
        ->and($row['resolved_line_total'])->toBe(168000);

    $fresh = $product->fresh();
    expect((int) $fresh->price)->toBe(100000)
        ->and((int) $fresh->extra_image_price)->toBe(20000);

    // Cùng lúc đó khách khác vẫn ăn đúng giá web (quy tắc 1).
    expect(cpolPrice(cpolUser('khac'), $product, 7)['resolved_line_total'])->toBe(140000);
});

it('+20% cho kết quả y hệt một bảng giá cao hơn 20% — kể cả khi khách có chiết khấu theo sản phẩm', function () {
    $customer = cpolUser('tuongduong');
    $web = cpolProduct(100000, 5, 20000);
    $higher = cpolProduct(120000, 5, 24000);

    foreach ([$web, $higher] as $product) {
        CustomerProductDiscount::query()->create([
            'user_id' => $customer->id,
            'product_id' => $product->id,
            'discount_type' => CustomerProductDiscount::TYPE_PERCENT,
            'discount_value' => 10,
        ]);
    }

    $adjusted = cpolPrice($customer, $web, 7, 20.0);
    $reference = cpolPrice($customer, $higher, 7, 0.0);

    expect($adjusted['resolved_line_total'])->toBe($reference['resolved_line_total'])
        ->and($adjusted['resolved_discount_amount'])->toBe($reference['resolved_discount_amount'])
        ->and($adjusted['resolved_base_price'])->toBe($reference['resolved_base_price'])
        // Chiết khấu 10% tính trên giá ĐÃ điều chỉnh: (120.000 − 12.000) + 2 × (24.000 − 2.400).
        ->and($adjusted['resolved_line_total'])->toBe(151200);
});

it('phụ kiện lấy giá từ bảng giá cũng điều chỉnh: chân đế 20.000 → 24.000', function () {
    $customer = cpolUser('chande', 20);
    $product = cpolProduct(100000);

    $row = cpolPrice($customer, $product, 1, null, ['has_stand' => true]);

    expect($row['resolved_has_stand'])->toBeTrue()
        ->and($row['resolved_stand_price'])->toBe(24000)
        ->and($row['resolved_line_total'])->toBe(144000)
        // Phiếu cho xưởng ghi đúng số tiền đã thu.
        ->and($row['print_note'])->toContain('24,000');
});

it('giá COMBO riêng của khách không bị điều chỉnh; bộ không khớp combo thì ăn giá đã điều chỉnh', function () {
    ['customer' => $customer, 'p20' => $p20, 'p13' => $p13, 'p15' => $p15] = cpolComboFixture(20);

    $combo = cpolComboLine($customer, [[$p20, 1], [$p13, 2], [$p15, 2]]);
    expect($combo['resolved_frame_combo_code'])->toBe('BKTC-CP1')
        ->and($combo['resolved_line_total'])->toBe(180000)
        ->and($combo['resolved_extra_image_price'])->toBe(0);

    // Chân đế CỘNG THÊM vào combo lấy giá từ bảng giá ⇒ vẫn điều chỉnh: 180.000 + 24.000.
    $withStand = cpolComboLine($customer, [[$p20, 1], [$p13, 2], [$p15, 2]], hasStand: true);
    expect($withStand['resolved_stand_price'])->toBe(24000)
        ->and($withStand['resolved_line_total'])->toBe(204000);

    // Thiếu một ảnh ⇒ không khớp combo ⇒ giá BKTC thường ĐÃ điều chỉnh: (125.000 + 35.000) × 1,2.
    $regular = cpolComboLine($customer, [[$p20, 1], [$p13, 2], [$p15, 1]]);
    expect($regular['resolved_frame_combo_code'])->toBeNull()
        ->and($regular['resolved_line_total'])->toBe(192000);

    // Đối chứng: cùng bộ, 0% ⇒ đúng giá bảng (160.000 như FrameComboPricingTest).
    expect(cpolComboLine($customer, [[$p20, 1], [$p13, 2], [$p15, 1]], percent: 0.0)['resolved_line_total'])->toBe(160000);
});

it('BKTC cộng giá các cỡ TRƯỚC rồi mới điều chỉnh MỘT lần — bản tính trước ở admin phải làm y hệt', function () {
    $customer = cpolUser('bktc-tron', 10);
    $bktc = ProductCategory::query()->create(['code' => 'BKTC', 'name' => 'Bộ khung tự chọn', 'is_active' => true]);

    $a = cpolProduct(12345, 1, 12345, $bktc, 20, 30);
    $b = cpolProduct(12345, 1, 12345, $bktc, 13, 18);
    $c = cpolProduct(12345, 1, 12345, $bktc, 15, 21);

    $row = cpolComboLine($customer, [[$a, 1], [$b, 1], [$c, 1]]);

    // 37.035 × 1,1 = 40.738,5 → 40.739. Điều chỉnh từng cỡ rồi mới cộng sẽ ra 3 × 13.580 = 40.740.
    expect($row['resolved_base_price'])->toBe(40739)
        ->and($row['resolved_line_total'])->toBe(40739);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Chép lên đơn + tính lại đơn cũ (quy tắc 4)
// ─────────────────────────────────────────────────────────────────────────────

it('nhân viên của shop đặt đơn: đơn ăn chính sách của CHỦ và chép % lên đơn', function () {
    Bus::fake();
    Storage::fake('public');

    $owner = cpolUser('chu', 20);
    cpolAddress($owner);
    $member = cpolUser('nhanvien', 0, $owner);
    $product = cpolProduct(100000);

    Sanctum::actingAs($member);

    $this->postJson('/api/v1/user/orders', cpolOrderPayload($product, cpolImage($member, 'dat.jpg')))
        ->assertOk()
        ->assertJsonPath('status', true);

    $order = Order::query()->where('user_id', $member->id)->latest('id')->firstOrFail();

    expect($order->priceAdjustmentPercent())->toBe(20.0)
        ->and((int) $order->total_amount)->toBe(120000)
        ->and((int) $order->items()->first()->line_total)->toBe(120000)
        ->and($order->payment_required_before_production)->toBeFalse();

    // Chủ shop đổi chính sách SAU khi đặt ⇒ đơn cũ giữ nguyên.
    $owner->forceFill(['price_adjustment' => 0])->save();

    $fresh = $order->fresh();
    expect($fresh->priceAdjustmentPercent())->toBe(20.0)
        ->and((int) $fresh->total_amount)->toBe(120000);
});

it('admin sửa đơn cũ: tính theo % CHÉP TRÊN ĐƠN, không theo chính sách hiện tại', function () {
    Storage::fake('public');
    Bus::fake([GenerateOrderRecognitionArtifactsJob::class, ComposeOrderImagesJob::class, PrintOrderReceiptJob::class]);

    // Đơn đặt lúc khách còn +20%; nay khách đã lên +50%.
    $owner = cpolUser('snapshot', 50);
    $product = cpolProduct(100000, 1, 50000);
    $order = cpolSnapshotOrder($owner, $product, 20, Order::STATUS_PRINTING, 'a.jpg');

    Sanctum::actingAs(cpolAdmin());

    $item = $order->items()->first();
    $this->putJson("/api/v1/admin/orders/{$order->id}/items", [
        'items' => [[
            'id' => $item->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'images' => [cpolImage($owner, 's1.jpg'), cpolImage($owner, 's2.jpg')],
        ]],
    ])->assertOk()->assertJsonPath('status', true);

    // 120.000 (bộ, +20%) + 1 ảnh vượt 60.000 (+20%) — KHÔNG phải 150.000 + 75.000 (+50%).
    $fresh = $order->fresh();
    expect((int) $fresh->items()->first()->line_total)->toBe(180000)
        ->and((int) $fresh->total_amount)->toBe(180000)
        ->and($fresh->priceAdjustmentPercent())->toBe(20.0);
});

it('khách tự thêm ảnh vào đơn đang chờ: tính theo % chép trên đơn', function () {
    Storage::fake('public');
    Bus::fake();

    // Đơn đặt lúc khách còn +20%; nay khách đã về 0%.
    $owner = cpolUser('khach-sua', 0);
    $product = cpolProduct(100000, 1, 50000);
    $first = cpolImage($owner, 'u1.jpg');
    $order = cpolSnapshotOrder($owner, $product, 20, Order::STATUS_CREATED, $first);

    Sanctum::actingAs($owner);

    $item = $order->items()->first();
    $this->putJson("/api/v1/user/orders/{$order->id}/items", [
        'items' => [[
            'id' => $item->id,
            'images' => [$first, cpolImage($owner, 'u2.jpg')],
        ]],
    ])->assertOk()->assertJsonPath('status', true);

    $fresh = $order->fresh();
    expect((int) $fresh->items()->first()->line_total)->toBe(180000)
        ->and((int) $fresh->total_amount)->toBe(180000);
});
