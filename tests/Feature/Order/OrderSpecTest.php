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
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/**
 * Quy cách đơn cho trạm in phiếu ở xưởng — `GET /api/workshop/order/{mã}`.
 *
 * Khoá luật chân đế (chốt 2026-09-13): khách tích chân là xưởng phải lắp, nên `chan_de`
 * báo "Có chân" cho MỌI loại hàng — kể cả Bộ khung tự chọn thường, nơi chân đế 0đ vì
 * đã gồm trong giá. Trước đó route chỉ báo chân đế cho album, nên phiếu ở xưởng không
 * bao giờ in được chân của bộ khung.
 */
const WORKSHOP_SPEC_TOKEN = 'workshop-spec-token';

beforeEach(function () {
    config(['services.workshop.callback_token' => WORKSHOP_SPEC_TOKEN]);
});

function workshopSpecOrder(): Order
{
    $owner = User::query()->create([
        'name' => 'Chủ đơn quy cách',
        'username' => 'workshop-spec-owner',
        'email' => 'workshop-spec-owner@example.com',
        'phone' => '0903333555',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'email_verified_at' => now(),
    ]);

    return Order::query()->create([
        'code' => 'OD'.strtoupper(substr(md5((string) mt_rand()), 0, 6)),
        'user_id' => $owner->id,
        'status' => Order::STATUS_IN_PRODUCTION,
        'total_amount' => 0,
        'rush' => false,
        'rush_surcharge' => 0,
    ]);
}

/**
 * Dòng đơn thuộc đúng chuyên mục cần kiểm — route đọc chuyên mục qua
 * `items.product.category`, nên dòng phải trỏ vào một sản phẩm thật.
 *
 * @param  array<string, mixed>  $attributes
 */
function workshopSpecItem(Order $order, string $categoryCode, string $categoryName, array $attributes = []): OrderItem
{
    static $seq = 0;
    $seq++;

    $category = ProductCategory::query()->firstOrCreate(
        ['code' => $categoryCode],
        ['name' => $categoryName, 'is_active' => true],
    );

    $product = Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => 'HSF'.$seq, 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'HSG'.$seq, 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'HST'.$seq, 'name' => 'NK1', 'is_active' => true])->id,
        'code' => 'HSP'.$seq,
        'name' => $categoryName.' '.$seq,
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 100000,
        'quantity' => 1,
        'extra_image_price' => 100000,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);

    return OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'quantity' => 1,
        'has_stand' => false,
        ...$attributes,
    ]);
}

/**
 * @return array<string, mixed>
 */
function workshopSpecRow(TestResponse $response, OrderItem $item): array
{
    $row = collect($response->json('data.items'))->firstWhere('item_id', $item->id);

    expect($row)->not->toBeNull('Route không trả dòng đơn #'.$item->id);

    return $row;
}

function fetchWorkshopSpec(Order $order): TestResponse
{
    return test()->withHeader('X-WORKSHOP-TOKEN', WORKSHOP_SPEC_TOKEN)
        ->getJson('/api/workshop/order/'.$order->code)
        ->assertSuccessful();
}

it('bộ khung tự chọn tích chân thì phiếu xưởng báo "Có chân" dù chân đế 0đ', function () {
    $order = workshopSpecOrder();
    $bktc = workshopSpecItem($order, 'BKTC', 'Bộ khung tự chọn', ['has_stand' => true, 'stand_price' => 0]);

    $row = workshopSpecRow(fetchWorkshopSpec($order), $bktc);

    expect($row['chan_de'])->toBe('Có chân')
        // Lót + hộp vẫn chỉ dành cho album — không được vạ lây theo chân đế.
        ->and($row['lot_album'])->toBeNull()
        ->and($row['hop_dung'])->toBeNull();
});

it('hàng không phải album mà không tích chân thì không có dòng chân đế nào', function () {
    $order = workshopSpecOrder();
    $bktc = workshopSpecItem($order, 'BKTC', 'Bộ khung tự chọn');
    $photo = workshopSpecItem($order, 'AP', 'Ảnh phóng');

    $response = fetchWorkshopSpec($order);

    expect(workshopSpecRow($response, $bktc)['chan_de'])->toBeNull()
        ->and(workshopSpecRow($response, $photo)['chan_de'])->toBeNull();
});

it('album giữ nguyên cách báo chân đế như trước', function () {
    $order = workshopSpecOrder();
    $plain = workshopSpecItem($order, 'ALB', 'ALBUM');
    $withStand = workshopSpecItem($order, 'ALB', 'ALBUM', ['has_stand' => true]);

    $response = fetchWorkshopSpec($order);

    expect(workshopSpecRow($response, $plain)['is_album'])->toBeTrue()
        ->and(workshopSpecRow($response, $plain)['chan_de'])->toBe('Không chân')
        ->and(workshopSpecRow($response, $withStand)['chan_de'])->toBe('Có chân');
});
