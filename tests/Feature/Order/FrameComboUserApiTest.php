<?php

/**
 * `GET /v1/user/frame-combos` — combo BKTC của khách đang đăng nhập, để trang tạo đơn
 * hiện số tạm tính KHỚP số backend thực thu.
 *
 * Ba chốt phải giữ y hệt đường tính tiền thật, sai cái nào cũng là khách xem một giá rồi
 * bị thu một giá khác:
 *
 *  1. Tra theo CHỦ SHOP (`parentAccount`), không phải người bấm nút.
 *  2. Chỉ trả combo đang BẬT — combo tắt không được áp thì cũng không được hiện.
 *  3. Nhân viên không xem được tiền thì không đọc được combo: mở tab Network là thấy
 *     nguyên bảng giá thoả thuận của chủ shop.
 */

use App\Models\CustomerFrameCombo;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function comboApiOwner(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'username' => 'owner-combo-'.uniqid(),
        'is_staff' => User::IS_USER,
        'status' => User::ACTIVE,
    ], $overrides));
}

function comboApiBktcProduct(): Product
{
    // Mã danh mục phụ chạy theo BỘ ĐẾM chứ không random: `random_int()` từng
    // đụng UNIQUE `face_types.code` khi một test dựng 4 mã khung (đã dính khi chạy cả bộ
    // test ngày 09/09/2026). Bộ đếm tăng suốt tiến trình nên không lặp kể cả qua các test.
    static $seq = 0;
    $seq++;
    $category = ProductCategory::query()->firstOrCreate(
        ['code' => 'BKTC'],
        ['name' => 'Bộ khung tự chọn', 'is_active' => true]
    );

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => 'UF'.$seq, 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'UG'.$seq, 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'UT'.$seq, 'name' => 'NK1', 'is_active' => true])->id,
        'code' => 'UBP'.$seq,
        'name' => 'BKTC 20X30',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 50000,
        'quantity' => 1,
        'extra_image_price' => 50000,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

function comboApiMake(User $owner, string $code, bool $isActive = true): CustomerFrameCombo
{
    $combo = CustomerFrameCombo::query()->create([
        'user_id' => $owner->id,
        'code' => $code,
        'name' => 'Combo '.$code,
        'price' => 180000,
        'is_active' => $isActive,
    ]);
    $combo->items()->create(['product_id' => comboApiBktcProduct()->id, 'quantity' => 2]);

    return $combo;
}

it('trả combo đang bật của khách đang đăng nhập', function () {
    $owner = comboApiOwner();
    comboApiMake($owner, 'BKTC-U01');
    Sanctum::actingAs($owner);

    $response = $this->getJson('/api/v1/user/frame-combos');

    $response->assertOk()->assertJsonPath('status', true);

    expect($response->json('result'))->toHaveCount(1)
        ->and($response->json('result.0.code'))->toBe('BKTC-U01')
        ->and($response->json('result.0.price'))->toBe(180000)
        ->and($response->json('result.0.items'))->toHaveCount(1)
        ->and($response->json('result.0.items.0.quantity'))->toBe(2);
});

it('không trả combo đang tắt', function () {
    $owner = comboApiOwner();
    comboApiMake($owner, 'BKTC-OFF', isActive: false);
    Sanctum::actingAs($owner);

    expect($this->getJson('/api/v1/user/frame-combos')->json('result'))->toBe([]);
});

it('không trả combo của khách khác', function () {
    comboApiMake(comboApiOwner(), 'BKTC-KHAC');
    Sanctum::actingAs(comboApiOwner());

    expect($this->getJson('/api/v1/user/frame-combos')->json('result'))->toBe([]);
});

it('nhân viên đặt hộ đọc combo của CHỦ SHOP chứ không phải của mình', function () {
    $owner = comboApiOwner();
    comboApiMake($owner, 'BKTC-CHUSHOP');

    // Nhân viên cửa hàng: `parent_user_id` trỏ về chủ shop.
    $staff = comboApiOwner(['parent_user_id' => $owner->id]);
    Sanctum::actingAs($staff);

    $result = $this->getJson('/api/v1/user/frame-combos')->json('result');

    // Nhân viên KHÔNG được xem tiền (`can_view_finance` = false vì không phải tài khoản
    // chủ), nên đọc ra rỗng — trang tạo đơn của họ vốn đã ẩn toàn bộ tạm tính.
    expect($staff->can_view_finance)->toBeFalse()
        ->and($result)->toBe([]);
});
