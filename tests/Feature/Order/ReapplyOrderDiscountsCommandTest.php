<?php

use App\Models\CustomerProductDiscount;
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

uses(RefreshDatabase::class);

// Lệnh lưu bản sao trước khi ghi. Bài test nào chạy `--apply` cũng đẻ một file — dọn ngay để
// chạy test không để lại rác trên đĩa.
afterEach(function () {
    array_map('unlink', glob(storage_path('app/backups/reapply-discounts-*.json')) ?: []);
});

/**
 * `order:reapply-discounts` tính lại một đơn ĐÃ LẬP theo bảng chiết khấu HIỆN TẠI.
 *
 * Vì sao cần: đơn chụp chiết khấu tại thời điểm lập. Khai chiết khấu cho khách SAU khi đơn
 * đã lên thì đơn cũ giữ giá cũ mãi. Sổ thật 10/09/2026, đơn `2601FO`: lập 08/09 14:59, chiết
 * khấu ảnh bàn 20x30 khai 09/09 11:26 ⇒ dòng đó thu 35.000/ảnh thay vì 30.000.
 *
 * Ba thứ PHẢI khoá bằng test vì hỏng cái nào cũng là mất tiền im lặng:
 *  1. mặc định KHÔNG ghi gì;
 *  2. đơn ĐÃ phát hành hoá đơn sang kế toán thì phải TỪ CHỐI, vì lệnh này không đẩy lại
 *     sang kế toán — sửa lén là hai hệ thống lệch nhau mà không ai biết;
 *  3. tiền lấy từ `AdminOrderEditService`, và tổng đơn phải bằng tổng dòng cộng phụ phí.
 */
function reapplyDiscountCustomer(string $suffix): User
{
    return User::query()->create([
        'name' => 'Reapply Owner'.$suffix,
        'username' => 'reapply'.$suffix,
        'email' => 'reapply'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0917000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

function reapplyDiscountProduct(): Product
{
    $category = ProductCategory::query()->firstOrCreate(['code' => 'AB'], ['name' => 'Ảnh Bàn', 'is_active' => true]);
    $faceType = FaceType::query()->firstOrCreate(['code' => '4K'], ['name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->firstOrCreate(['code' => 'VT'], ['name' => 'Viền', 'is_active' => true]);
    $frameType = FrameType::query()->firstOrCreate(['code' => 'VT1'], ['name' => 'Viền Trắng', 'is_active' => true]);

    return Product::query()->firstOrCreate(['code' => 'B20304KVT'], [
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'name' => '20X30 4K Viền Trắng',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 35000,
        'quantity' => 1,
        'extra_image_price' => 35000,
        'is_active' => true,
    ]);
}

/**
 * Đơn lập TRƯỚC khi có chiết khấu: dòng ghi nguyên giá, `discount_amount` = 0.
 */
function reapplyDiscountOrder(User $owner, ?string $invoicedAt = null): Order
{
    $product = reapplyDiscountProduct();

    $order = Order::query()->create([
        'code' => 'RD'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => Order::STATUS_DELIVERED,
        'total_amount' => 35000,
        'rush' => false,
        'rush_surcharge' => 0,
        'accountant_invoiced_at' => $invoicedAt,
    ]);

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => 'B20304KVT',
        'product_name' => '20X30 4K Viền Trắng - 20x30',
        'base_price' => 35000,
        'quantity' => 1,
        'included_quantity' => 1,
        'uploaded_quantity' => 1,
        'extra_quantity' => 0,
        'extra_image_price' => 35000,
        'images' => ['orders/rd/anh-1.jpg'],
        'discount_type' => null,
        'discount_value' => 0,
        'discount_amount' => 0,
        'line_total' => 35000,
    ]);

    return $order->fresh(['items']);
}

/** Chiết khấu khai MUỘN — sau khi đơn đã lập. Đúng hình dạng của id 142 trên sổ thật. */
function reapplyDiscountRow(User $owner): CustomerProductDiscount
{
    return CustomerProductDiscount::query()->create([
        'user_id' => $owner->id,
        'product_id' => reapplyDiscountProduct()->id,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 5000,
    ]);
}

it('mặc định chỉ chạy thử — KHÔNG ghi một dòng nào', function () {
    $owner = reapplyDiscountCustomer('-thu');
    $order = reapplyDiscountOrder($owner);
    reapplyDiscountRow($owner);

    $this->artisan('orders:reapply-discounts '.$order->code)
        ->expectsOutputToContain('CHẠY THỬ')
        ->assertSuccessful();

    $order->refresh();
    expect((int) $order->total_amount)->toBe(35000)
        ->and((int) $order->items()->first()->line_total)->toBe(35000)
        ->and((int) $order->items()->first()->discount_amount)->toBe(0);
});

it('--apply ghi lại tiền dòng, chiết khấu và tổng đơn', function () {
    $owner = reapplyDiscountCustomer('-apply');
    $order = reapplyDiscountOrder($owner);
    reapplyDiscountRow($owner);

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply')->assertSuccessful();

    $order->refresh();
    $item = $order->items()->first();

    expect((int) $item->discount_amount)->toBe(5000)
        ->and((int) $item->line_total)->toBe(30000)
        ->and($item->discount_type)->toBe(CustomerProductDiscount::TYPE_FIXED)
        ->and((int) $order->total_amount)->toBe(30000);
});

/**
 * Phụ phí GẤP là phần trăm của tiền hàng, nên tiền hàng đổi thì nó phải đổi theo — đây là
 * hành vi của chính `AdminOrderEditService`, lệnh chỉ chép xuống. Đơn `2601FO` không gấp
 * (phụ phí 0 cả trước lẫn sau) nên nhánh này không đụng tới nó, nhưng lệnh dùng lại được
 * cho đơn gấp thì phải khoá luôn ở đây.
 */
it('tính lại phụ phí gấp theo tiền hàng MỚI, tổng đơn luôn bằng tổng dòng cộng phụ phí', function () {
    $owner = reapplyDiscountCustomer('-tong');
    $order = reapplyDiscountOrder($owner);
    $order->forceFill(['rush' => true, 'rush_surcharge' => 3500, 'total_amount' => 38500])->save();
    reapplyDiscountRow($owner);

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply')->assertSuccessful();

    $order->refresh();

    // 35.000 - 5.000 = 30.000 tiền hàng ⇒ phụ phí gấp 10% = 3.000, KHÔNG giữ 3.500 cũ.
    expect((int) $order->items()->sum('line_total'))->toBe(30000)
        ->and((int) $order->rush_surcharge)->toBe(3000)
        ->and((int) $order->total_amount)
        ->toBe((int) $order->items()->sum('line_total') + (int) $order->rush_surcharge)
        ->toBe(33000);
});

it('TỪ CHỐI đơn đã phát hành hoá đơn sang kế toán khi chưa có --force-invoiced', function () {
    $owner = reapplyDiscountCustomer('-hd');
    $order = reapplyDiscountOrder($owner, '2026-09-09 04:24:00');
    reapplyDiscountRow($owner);

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply')
        ->expectsOutputToContain('ĐÃ phát hành hoá đơn')
        ->assertFailed();

    $order->refresh();
    expect((int) $order->total_amount)->toBe(35000)
        ->and((int) $order->items()->first()->line_total)->toBe(35000);
});

it('--force-invoiced mở khoá đơn đã phát hành hoá đơn và cảnh báo phải sửa tay bên kế toán', function () {
    $owner = reapplyDiscountCustomer('-force');
    $order = reapplyDiscountOrder($owner, '2026-09-09 04:24:00');
    reapplyDiscountRow($owner);

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply --force-invoiced')
        ->expectsOutputToContain('KẾ TOÁN')
        ->assertSuccessful();

    $order->refresh();
    expect((int) $order->total_amount)->toBe(30000);
});

it('đơn đã khớp bảng chiết khấu thì báo không có gì để sửa và không ghi', function () {
    $owner = reapplyDiscountCustomer('-khop');
    $order = reapplyDiscountOrder($owner);

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply')
        ->expectsOutputToContain('Không có gì để sửa')
        ->assertSuccessful();

    $order->refresh();
    expect((int) $order->total_amount)->toBe(35000)
        ->and((int) $order->items()->first()->line_total)->toBe(35000);
});

it('lưu bản sao tiền cũ ra file TRƯỚC khi ghi', function () {
    $owner = reapplyDiscountCustomer('-backup');
    $order = reapplyDiscountOrder($owner);
    reapplyDiscountRow($owner);

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply')->assertSuccessful();

    $backups = glob(storage_path('app/backups/reapply-discounts-'.$order->code.'-*.json'));
    expect($backups)->toHaveCount(1);

    $saved = json_decode((string) file_get_contents($backups[0]), true);
    expect((int) $saved['order']['total_amount'])->toBe(35000)
        ->and((int) $saved['items'][0]['line_total'])->toBe(35000)
        ->and((int) $saved['items'][0]['discount_amount'])->toBe(0);

});

it('không tìm thấy đơn thì trả lỗi chứ không im lặng thành công', function () {
    $this->artisan('orders:reapply-discounts KHONG-CO-DON-NAY')
        ->expectsOutputToContain('Không tìm thấy đơn')
        ->assertFailed();
});

/*
 * ------------------------------------------------------------------------------------------
 * Cột `orders.total_amount` lệch sẵn — 1.066/1.794 đơn trên sổ thật (10/09/2026) lưu 0 trong
 * khi các dòng vẫn đủ tiền. `AdminOrderEditService` lấy cột đó làm mốc "trước", nên nếu không
 * chặn thì lệnh khoe "Tổng đơn: 0 -> 1.520.000" — nhìn như đang tăng tiền của khách một triệu
 * rưỡi, trong khi chiết khấu chỉ đổi vài nghìn.
 * ------------------------------------------------------------------------------------------
 */

it('TỪ CHỐI ghi khi cột tổng của đơn vốn đã lệch với các dòng', function () {
    $owner = reapplyDiscountCustomer('-cu');
    $order = reapplyDiscountOrder($owner);
    $order->forceFill(['total_amount' => 0])->save();   // đơn cũ: cột tổng chưa từng được ghi
    reapplyDiscountRow($owner);

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply')
        ->expectsOutputToContain('LỆCH')
        ->expectsOutputToContain('--force-stale-total')
        ->assertFailed();

    $order->refresh();
    expect((int) $order->total_amount)->toBe(0)
        ->and((int) $order->items()->first()->line_total)->toBe(35000);
});

it('tách bạch phần do chiết khấu, KHÔNG gộp vào chênh lệch của cột tổng cũ', function () {
    $owner = reapplyDiscountCustomer('-tach');
    $order = reapplyDiscountOrder($owner);
    $order->forceFill(['total_amount' => 0])->save();
    reapplyDiscountRow($owner);

    // Chiết khấu chỉ làm giảm 5.000 — con số này phải hiện ra, chứ không phải "+30.000"
    // do cột tổng nhảy từ 0 lên.
    $this->artisan('orders:reapply-discounts '.$order->code)
        ->expectsOutputToContain('do chiết khấu: -5,000')
        ->assertFailed();
});

it('--force-stale-total mở khoá và ghi lại cả cột tổng cho đúng', function () {
    $owner = reapplyDiscountCustomer('-forcetong');
    $order = reapplyDiscountOrder($owner);
    $order->forceFill(['total_amount' => 0])->save();
    reapplyDiscountRow($owner);

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply --force-stale-total')
        ->assertSuccessful();

    $order->refresh();
    expect((int) $order->items()->first()->line_total)->toBe(30000)
        ->and((int) $order->total_amount)->toBe(30000);
});

it('chiết khấu đã khớp mà cột tổng lệch thì nói rõ chỉ còn cột tổng', function () {
    $owner = reapplyDiscountCustomer('-chikhop');
    $order = reapplyDiscountOrder($owner);
    $order->forceFill(['total_amount' => 0])->save();   // không khai chiết khấu nào

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply')
        ->expectsOutputToContain('Chiết khấu đã khớp')
        ->assertFailed();

    $order->refresh();
    expect((int) $order->total_amount)->toBe(0);
});

/*
 * ------------------------------------------------------------------------------------------
 * Đơn cũ chưa ghi tiền xuống dòng — 2.594/4.416 dòng hàng trên sổ thật (10/09/2026) có
 * `line_total` = 0. Tính lại một đơn như thế là ĐỊNH GIÁ LẠI theo bảng giá hôm nay, không phải
 * áp lại chiết khấu, mà số tiền khách đã chốt hồi đó không nằm ở đâu để đối chiếu.
 * ------------------------------------------------------------------------------------------
 */

it('TỪ CHỐI đơn có dòng chưa từng ghi tiền, kể cả khi có --force-stale-total', function () {
    $owner = reapplyDiscountCustomer('-rong');
    $order = reapplyDiscountOrder($owner);
    $order->items()->update(['line_total' => 0]);
    $order->forceFill(['total_amount' => 0])->save();
    reapplyDiscountRow($owner);

    $this->artisan('orders:reapply-discounts '.$order->code.' --apply --force-stale-total --force-invoiced')
        ->expectsOutputToContain('CHƯA TỪNG có tiền')
        ->assertFailed();

    $order->refresh();
    expect((int) $order->items()->first()->line_total)->toBe(0)
        ->and((int) $order->total_amount)->toBe(0);
});
