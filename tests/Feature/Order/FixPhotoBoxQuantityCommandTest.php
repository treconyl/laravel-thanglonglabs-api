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

uses(RefreshDatabase::class);

/**
 * `orders:fix-photo-box-quantity` truy thu tiền hộp đựng ảnh phóng của đơn tạo TRƯỚC
 * 09/09/2026 — thời kỳ mọi phụ kiện đều nhân `quantity` (số BỘ), nên khách gửi 2 ảnh 60x90
 * trong 1 bộ chỉ bị thu 1 hộp thay vì 2.
 *
 * Đây là lệnh SỬA TIỀN ĐÃ CHỐT với khách nên hai thứ phải khoá bằng test: mặc định KHÔNG
 * ghi gì, và số hộp phải suy từ `printedPhotoCount()` chứ không hard-code.
 */
function createBoxFixOwner(string $suffix): User
{
    return User::query()->create([
        'name' => 'Box Fix Owner'.$suffix,
        'username' => 'box-fix'.$suffix,
        'email' => 'box-fix'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0918000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

function createPhotoEnlargementCategoryProduct(): Product
{
    $category = ProductCategory::query()->firstOrCreate(['code' => 'AP'], ['name' => 'Ảnh Phóng', 'is_active' => true]);
    $faceType = FaceType::query()->firstOrCreate(['code' => '4K'], ['name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->firstOrCreate(['code' => 'VB'], ['name' => 'Viền', 'is_active' => true]);
    $frameType = FrameType::query()->firstOrCreate(['code' => 'VB1'], ['name' => 'Viền Bạc', 'is_active' => true]);

    return Product::query()->firstOrCreate(['code' => 'AP60904KVB'], [
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'name' => '60X90 4K Viền Bạc',
        'width_cm' => 60,
        'height_cm' => 90,
        'price' => 175000,
        'quantity' => 1,
        'extra_image_price' => 175000,
        'is_active' => true,
    ]);
}

/** Shape thật của đơn 2601BI: 1 bộ, khách gửi 2 ảnh ⇒ đúng 2 hộp, đã thu 1. */
function createLegacyPhotoBoxOrder(User $owner, int $uploaded = 2, int $rushSurcharge = 0): Order
{
    $product = createPhotoEnlargementCategoryProduct();
    $lineTotal = 175000 * $uploaded + 30000;

    $order = Order::query()->create([
        'code' => 'OD'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => Order::STATUS_DELIVERED,
        'total_amount' => $lineTotal + $rushSurcharge,
        'rush' => $rushSurcharge > 0,
        'rush_surcharge' => $rushSurcharge,
    ]);

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => 'AP60904KVB',
        'product_name' => '60X90 4K Viền Bạc - 60x90',
        'base_price' => 175000,
        'quantity' => 1,
        'included_quantity' => 1,
        'uploaded_quantity' => $uploaded,
        'extra_quantity' => $uploaded - 1,
        'extra_image_price' => 175000,
        'album_box' => true,
        'album_box_type' => 'photo',
        'box_price' => 30000,
        'box_quantity' => null,   // đơn CŨ: chưa có cột này lúc tạo
        'line_total' => $lineTotal,
    ]);

    return $order->fresh();
}

it('chạy thử thì KHÔNG ghi gì vào DB', function () {
    $order = createLegacyPhotoBoxOrder(createBoxFixOwner('-thu'));

    $this->artisan('orders:fix-photo-box-quantity')
        ->expectsOutputToContain('CHẠY THỬ')
        ->assertSuccessful();

    $order->refresh();
    expect((int) $order->total_amount)->toBe(380000)
        ->and($order->items()->first()->box_quantity)->toBeNull()
        ->and((int) $order->items()->first()->line_total)->toBe(380000);
});

it('truy thu đúng 1 hộp còn thiếu và cộng vào tổng đơn', function () {
    $order = createLegacyPhotoBoxOrder(createBoxFixOwner('-apply'));

    $this->artisan('orders:fix-photo-box-quantity --apply')->assertSuccessful();

    $item = $order->items()->first();
    $order->refresh();

    // 2 ảnh in ra ⇒ 2 hộp; trước đó chỉ thu 1 nên bù đúng 30.000.
    expect($item->box_quantity)->toBe(2)
        ->and((int) $item->line_total)->toBe(410000)
        ->and((int) $order->total_amount)->toBe(410000);
});

it('bỏ qua dòng đã thu đủ hộp — không truy thu hai lần', function () {
    $owner = createBoxFixOwner('-du');
    $order = createLegacyPhotoBoxOrder($owner, uploaded: 1);

    $this->artisan('orders:fix-photo-box-quantity')
        ->expectsOutputToContain('Không có dòng nào thiếu tiền')
        ->assertSuccessful();

    expect((int) $order->fresh()->total_amount)->toBe(205000);
});

it('chạy lại lần hai không cộng thêm đồng nào (idempotent)', function () {
    $order = createLegacyPhotoBoxOrder(createBoxFixOwner('-lan2'));

    $this->artisan('orders:fix-photo-box-quantity --apply')->assertSuccessful();
    $this->artisan('orders:fix-photo-box-quantity --apply')
        ->expectsOutputToContain('Không có dòng nào thiếu tiền')
        ->assertSuccessful();

    expect((int) $order->fresh()->total_amount)->toBe(410000);
});

it('tính lại phụ phí đơn gấp 10% theo tiền hàng mới', function () {
    // Tiền hàng cũ 380.000 ⇒ phụ phí 38.000. Bù 30.000 tiền hộp ⇒ hàng 410.000, phụ phí
    // phải thành 41.000, nếu không hoá đơn cộng không ra tổng.
    $order = createLegacyPhotoBoxOrder(createBoxFixOwner('-gap'), rushSurcharge: 38000);

    $this->artisan('orders:fix-photo-box-quantity --apply')->assertSuccessful();

    $order->refresh();
    expect((int) $order->rush_surcharge)->toBe(41000)
        ->and((int) $order->total_amount)->toBe(451000);
});

it('lọc theo --order chỉ đụng đúng đơn được nêu', function () {
    $target = createLegacyPhotoBoxOrder(createBoxFixOwner('-loc-1'));
    $other = createLegacyPhotoBoxOrder(createBoxFixOwner('-loc-2'));

    $this->artisan('orders:fix-photo-box-quantity --apply --order='.$target->code)->assertSuccessful();

    expect((int) $target->fresh()->total_amount)->toBe(410000)
        ->and((int) $other->fresh()->total_amount)->toBe(380000)
        ->and($other->items()->first()->box_quantity)->toBeNull();
});

it('không đụng đơn tạo theo luật mới (đã có box_quantity)', function () {
    $order = createLegacyPhotoBoxOrder(createBoxFixOwner('-moi'));
    $order->items()->first()->update(['box_quantity' => 2, 'line_total' => 410000]);
    $order->update(['total_amount' => 410000]);

    $this->artisan('orders:fix-photo-box-quantity --apply')
        ->expectsOutputToContain('Không có dòng nào thiếu tiền')
        ->assertSuccessful();

    expect((int) $order->fresh()->total_amount)->toBe(410000);
});
