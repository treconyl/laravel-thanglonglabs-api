<?php

/**
 * NHÂN VIÊN của cửa hàng (sub-account) KHÔNG được xem tiền (khách chốt 2026-09-05).
 *
 * Backend vẫn tính và LƯU đủ như cũ — chỉ là không TRẢ RA. Khoá ở tầng API chứ không
 * chỉ ẩn nút: giao diện đã ẩn từ trước (`canViewFinance` + chặn route trong
 * `user/layout.tsx`), nhưng nhân viên mở tab Network hoặc gọi thẳng API thì vẫn đọc
 * được số nếu Resource còn trả về.
 *
 * Ba nhóm ca: nhân viên KHÔNG thấy · chủ shop THẤY đủ · nhân sự nội bộ (admin) THẤY đủ
 * (màn quản trị phụ thuộc chính `OrderResource` này).
 */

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
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function moneyUser(string $suffix, string $isStaff = User::IS_USER, ?int $parent = null): User
{
    return User::query()->create([
        'name' => 'Money '.$suffix,
        'username' => 'money-'.$suffix,
        'email' => 'money-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0941000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'parent_user_id' => $parent,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

function moneyProduct(): Product
{
    // Mã danh mục phụ chạy theo BỘ ĐẾM chứ không random: hôm nay mỗi test chỉ gọi helper này
    // MỘT lần nên `random_int()` chưa kịp trùng, nhưng thêm lời gọi thứ hai vào cùng một test
    // là vỡ UNIQUE `face_types.code` (PriceAdjustmentTest đã đỏ đúng kiểu này ngày
    // 10/09/2026). Bộ đếm tăng suốt tiến trình, trùng là không thể.
    static $seq = 0;
    $seq++;

    $cat = ProductCategory::query()->create([
        'code' => 'MN'.$seq, 'name' => 'Ảnh Thường', 'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $cat->id,
        'face_type_id' => FaceType::query()->create(['code' => 'MF'.$seq, 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'MG'.$seq, 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'MT'.$seq, 'name' => 'Khong khung', 'is_active' => true])->id,
        'code' => 'MNP'.$seq,
        'name' => 'San pham test',
        'width_cm' => 20, 'height_cm' => 30,
        'price' => 100000, 'quantity' => 5, 'extra_image_price' => 20000,
        'color_name' => 'AL1A', 'is_active' => true,
    ]);
}

function moneyOrder(User $owner, Product $product): Order
{
    $order = Order::query()->create([
        'code' => 'MN'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => Order::STATUS_PRINTING,
        'total_amount' => 340000,
        'rush' => false,
        'rush_surcharge' => 40000,
    ]);

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_code' => $product->code,
        'product_name' => $product->name,
        'base_price' => 100000,
        'quantity' => 3,
        'included_quantity' => 5,
        'uploaded_quantity' => 6,
        'extra_quantity' => 1,
        'extra_image_price' => 20000,
        'stand_price' => 20000,
        'box_price' => 0,
        'lining_price' => 0,
        'discount_type' => 'fixed',
        'discount_value' => 1000,
        'discount_amount' => 5000,
        'line_total' => 300000,
        'images' => ['/storage/a.jpg'],
        'display_size_breakdown' => [[
            'width_cm' => 20, 'height_cm' => 30, 'quantity' => 5,
            'uploaded_quantity' => 6, 'extra_quantity' => 1,
            'extra_image_price' => 20000, 'extra_price_total' => 20000,
            'extra_discount_total' => 1000,
        ]],
    ]);

    return $order->fresh();
}

/** Mọi khoá TIỀN của một dòng hàng — dùng chung cho cả hai chiều kiểm tra. */
const MONEY_ITEM_KEYS = [
    'base_price', 'line_total', 'discount_type', 'discount_value', 'discount_amount',
    'stand_price', 'box_price', 'lining_price', 'extra_image_price',
];

it('nhân viên của shop KHÔNG nhận được bất kỳ con số tiền nào của đơn', function () {
    $owner = moneyUser('own-hide');
    $member = moneyUser('member-hide', User::IS_USER, $owner->id);
    // Đơn do CHÍNH nhân viên đặt — `visibleOrderUserIds()` trả `[$id]` cho sub-account
    // nên họ chỉ thấy đơn của mình. Đây đúng là tình huống khách mô tả.
    $order = moneyOrder($member, moneyProduct());

    Sanctum::actingAs($member);

    $res = test()->getJson('/api/v1/user/orders/'.$order->id)->assertOk();

    // Chốt trước: dòng hàng PHẢI có mặt. Thiếu chốt này thì mọi assert "null" bên dưới
    // đúng một cách rỗng tuếch khi endpoint không trả items.
    expect($res->json('result.items'))->toHaveCount(1);

    expect($res->json('result.total_amount'))->toBeNull()
        ->and($res->json('result.rush_surcharge'))->toBeNull();

    foreach (MONEY_ITEM_KEYS as $key) {
        expect($res->json('result.items.0.'.$key))->toBeNull("khoá {$key} vẫn lộ tiền cho nhân viên");
    }

    // Số lượng và cỡ vẫn phải còn — đó là thứ nhân viên cần để đối chiếu ảnh.
    expect($res->json('result.items.0.quantity'))->toBe(3)
        ->and($res->json('result.items.0.uploaded_quantity'))->toBe(6);
});

it('breakdown của dòng hàng cũng bị gỡ sạch các khoá tiền', function () {
    $owner = moneyUser('own-brk');
    $member = moneyUser('member-brk', User::IS_USER, $owner->id);
    $order = moneyOrder($member, moneyProduct());

    Sanctum::actingAs($member);

    $res = test()->getJson('/api/v1/user/orders/'.$order->id)->assertOk();
    $size = $res->json('result.items.0.display_size_breakdown.0');

    // Giấu line_total mà quên mảng này thì nhân viên vẫn cộng ra tiền.
    expect($size)->not->toHaveKey('extra_image_price')
        ->and($size)->not->toHaveKey('extra_price_total')
        ->and($size)->not->toHaveKey('extra_discount_total')
        // Phần SỐ LƯỢNG / CỠ giữ nguyên.
        ->and($size['width_cm'])->toBe(20)
        ->and($size['extra_quantity'])->toBe(1);
});

it('CHỦ SHOP vẫn thấy đầy đủ tiền', function () {
    $owner = moneyUser('own-see');
    $order = moneyOrder($owner, moneyProduct());

    Sanctum::actingAs($owner);

    $res = test()->getJson('/api/v1/user/orders/'.$order->id)->assertOk();

    expect((int) $res->json('result.total_amount'))->toBe(340000)
        ->and((int) $res->json('result.rush_surcharge'))->toBe(40000)
        ->and((int) $res->json('result.items.0.line_total'))->toBe(300000)
        ->and((int) $res->json('result.items.0.discount_amount'))->toBe(5000)
        ->and($res->json('result.items.0.display_size_breakdown.0'))->toHaveKey('extra_price_total');
});

it('nhân sự nội bộ (admin) vẫn thấy đầy đủ tiền — màn quản trị phụ thuộc vào đây', function () {
    $owner = moneyUser('own-admin');
    $order = moneyOrder($owner, moneyProduct());

    Sanctum::actingAs(moneyUser('staff-see', User::IS_STAFF));

    $res = test()->getJson('/api/v1/user/orders/'.$order->id)->assertOk();

    expect((int) $res->json('result.total_amount'))->toBe(340000)
        ->and((int) $res->json('result.items.0.line_total'))->toBe(300000);
});

it('nhân viên gọi /user/product-discounts nhận danh sách RỖNG', function () {
    $owner = moneyUser('own-disc');
    $product = moneyProduct();
    CustomerProductDiscount::query()->create([
        'user_id' => $owner->id, 'product_id' => $product->id,
        'discount_type' => 'fixed', 'discount_value' => 5000,
    ]);

    // Chủ shop: thấy cấu hình của mình.
    Sanctum::actingAs($owner);
    expect(test()->getJson('/api/v1/user/product-discounts')->assertOk()->json('result'))
        ->toHaveCount(1);

    // Nhân viên: rỗng, dù họ thuộc chính shop đó.
    Sanctum::actingAs(moneyUser('member-disc', User::IS_USER, $owner->id));
    expect(test()->getJson('/api/v1/user/product-discounts')->assertOk()->json('result'))
        ->toBe([]);
});

it('danh sách đơn của nhân viên cũng không kèm tiền', function () {
    $owner = moneyUser('own-list');
    $member = moneyUser('member-list', User::IS_USER, $owner->id);
    moneyOrder($member, moneyProduct());

    Sanctum::actingAs($member);

    // `OrderCollection::collection()` trả THẲNG {data, links, meta}, không bọc `result`.
    $res = test()->getJson('/api/v1/user/orders')->assertOk();

    expect($res->json('data'))->toHaveCount(1)
        ->and($res->json('data.0.total_amount'))->toBeNull()
        // Mã đơn vẫn phải còn để nhân viên tra cứu.
        ->and($res->json('data.0.code'))->not->toBeNull();
});
