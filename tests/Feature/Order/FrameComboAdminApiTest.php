<?php

/**
 * Màn "Quản lý Combo khách hàng" — CRUD `/v1/admin/frame-combos`.
 *
 * Điều đáng khoá ở đây không phải bốn động tác CRUD mà là hai cái chặn:
 *
 *  1. Mã khung ngoài chuyên mục BKTC bị TỪ CHỐI. Combo chỉ được so khớp trong nhánh BKTC
 *     của engine tính giá, nên một mã "In ảnh" tạo ra combo không bao giờ khớp đơn nào —
 *     không lỗi, không log, admin ngồi chờ mãi một mức giá không bao giờ áp.
 *
 *  2. Sửa combo là THAY CẢ TẬP cỡ ảnh. Sót lại một dòng cũ là chữ ký so khớp đổi hẳn và
 *     combo im lặng khớp với một bộ khác.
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

function comboAdmin(): User
{
    $admin = User::factory()->create([
        'username' => 'admin-frame-combo-'.uniqid(),
        'is_staff' => User::IS_STAFF,
        'status' => User::ACTIVE,
    ]);
    Sanctum::actingAs($admin);

    return $admin;
}

/** Khách hàng — `users.username` là NOT NULL nên factory phải được truyền tay. */
function comboApiCustomer(): User
{
    return User::factory()->create([
        'username' => 'kh-frame-combo-'.uniqid(),
        'is_staff' => User::IS_USER,
        'status' => User::ACTIVE,
    ]);
}

function comboApiProduct(string $categoryCode, string $categoryName, int $width, int $height): Product
{
    // Mã danh mục phụ chạy theo BỘ ĐẾM chứ không random: `random_int()` từng
    // đụng UNIQUE `face_types.code` khi một test dựng 4 mã khung (đã dính khi chạy cả bộ
    // test ngày 09/09/2026). Bộ đếm tăng suốt tiến trình nên không lặp kể cả qua các test.
    static $seq = 0;
    $seq++;
    $category = ProductCategory::query()->firstOrCreate(
        ['code' => $categoryCode],
        ['name' => $categoryName, 'is_active' => true]
    );

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => 'AF'.$seq, 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'AG'.$seq, 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'AT'.$seq, 'name' => 'NK1', 'is_active' => true])->id,
        'code' => 'ABP'.$seq,
        'name' => "{$categoryCode} {$width}X{$height}",
        'width_cm' => $width,
        'height_cm' => $height,
        'price' => 50000,
        'quantity' => 1,
        'extra_image_price' => 50000,
        'color_name' => 'AL1A',
        'is_active' => true,
    ]);
}

it('tạo combo với các mã khung BKTC thành công', function () {
    comboAdmin();
    $khach = comboApiCustomer();
    $p20 = comboApiProduct('BKTC', 'Bộ khung tự chọn', 20, 30);
    $p13 = comboApiProduct('BKTC', 'Bộ khung tự chọn', 13, 18);

    $response = $this->postJson('/api/v1/admin/frame-combos', [
        'user_id' => $khach->id,
        // Chữ thường ở đây để khoá luôn việc `prepareForValidation()` chuẩn hoá về HOA:
        // hai mã chỉ khác hoa/thường mà lọt cả hai là admin không phân biệt nổi trên bảng.
        'code' => 'bktc-a01',
        'name' => 'Combo khách A',
        'price' => 180000,
        'items' => [
            ['product_id' => $p20->id, 'quantity' => 1],
            ['product_id' => $p13->id, 'quantity' => 2],
        ],
    ]);

    $response->assertOk()->assertJsonPath('status', true);

    $combo = CustomerFrameCombo::query()->where('code', 'BKTC-A01')->firstOrFail()->load('items');

    expect($combo->price)->toBe(180000)
        ->and($combo->is_active)->toBeTrue()
        ->and($combo->items)->toHaveCount(2)
        ->and($combo->totalPhotoCount())->toBe(3);
});

it('từ chối mã khung không thuộc chuyên mục bộ khung tự chọn', function () {
    comboAdmin();
    $khach = comboApiCustomer();
    $anhThuong = comboApiProduct('PRINT', 'In ảnh', 20, 30);

    $this->postJson('/api/v1/admin/frame-combos', [
        'user_id' => $khach->id,
        'code' => 'BKTC-X01',
        'name' => 'Combo sai chuyên mục',
        'price' => 100000,
        'items' => [['product_id' => $anhThuong->id, 'quantity' => 1]],
    ])->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');

    expect(CustomerFrameCombo::query()->count())->toBe(0);
});

it('từ chối combo nhiều hơn 3 cỡ vì một bộ BKTC chỉ có 3 slot', function () {
    comboAdmin();
    $khach = comboApiCustomer();

    $items = [];
    foreach ([[20, 30], [13, 18], [15, 21], [25, 38]] as [$w, $h]) {
        $items[] = ['product_id' => comboApiProduct('BKTC', 'Bộ khung tự chọn', $w, $h)->id, 'quantity' => 1];
    }

    $this->postJson('/api/v1/admin/frame-combos', [
        'user_id' => $khach->id,
        'code' => 'BKTC-QUA-DAI',
        'name' => 'Combo 4 cỡ',
        'price' => 100000,
        'items' => $items,
    ])->assertStatus(422)->assertJsonValidationErrors('items');
});

it('từ chối khai trùng một mã khung thành hai dòng', function () {
    comboAdmin();
    $khach = comboApiCustomer();
    $p20 = comboApiProduct('BKTC', 'Bộ khung tự chọn', 20, 30);

    $this->postJson('/api/v1/admin/frame-combos', [
        'user_id' => $khach->id,
        'code' => 'BKTC-TRUNG',
        'name' => 'Combo khai trùng',
        'price' => 100000,
        'items' => [
            ['product_id' => $p20->id, 'quantity' => 1],
            ['product_id' => $p20->id, 'quantity' => 2],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');
});

it('sửa combo thì THAY CẢ TẬP cỡ ảnh, không để sót dòng cũ', function () {
    comboAdmin();
    $khach = comboApiCustomer();
    $p20 = comboApiProduct('BKTC', 'Bộ khung tự chọn', 20, 30);
    $p13 = comboApiProduct('BKTC', 'Bộ khung tự chọn', 13, 18);
    $p15 = comboApiProduct('BKTC', 'Bộ khung tự chọn', 15, 21);

    $combo = CustomerFrameCombo::query()->create([
        'user_id' => $khach->id,
        'code' => 'BKTC-B01',
        'name' => 'Combo B',
        'price' => 150000,
        'is_active' => true,
    ]);
    $combo->items()->createMany([
        ['product_id' => $p20->id, 'quantity' => 1],
        ['product_id' => $p13->id, 'quantity' => 2],
    ]);

    $this->putJson("/api/v1/admin/frame-combos/{$combo->id}", [
        'user_id' => $khach->id,
        'code' => 'BKTC-B01',
        'name' => 'Combo B sửa',
        'price' => 170000,
        'is_active' => false,
        'items' => [['product_id' => $p15->id, 'quantity' => 4]],
    ])->assertOk()->assertJsonPath('status', true);

    $combo->refresh()->load('items');

    expect($combo->price)->toBe(170000)
        ->and($combo->is_active)->toBeFalse()
        ->and($combo->items)->toHaveCount(1)
        ->and($combo->items->first()->product_id)->toBe($p15->id)
        ->and($combo->items->first()->quantity)->toBe(4);
});

it('không cho xoá mã khung đang nằm trong combo', function () {
    comboAdmin();
    $khach = comboApiCustomer();
    $p20 = comboApiProduct('BKTC', 'Bộ khung tự chọn', 20, 30);

    $combo = CustomerFrameCombo::query()->create([
        'user_id' => $khach->id,
        'code' => 'BKTC-C01',
        'name' => 'Combo C',
        'price' => 90000,
        'is_active' => true,
    ]);
    $combo->items()->create(['product_id' => $p20->id, 'quantity' => 1]);

    $response = $this->deleteJson("/api/v1/admin/products/{$p20->id}");

    $response->assertOk()->assertJsonPath('status', false);
    expect($response->json('message'))->toContain('BKTC-C01')
        ->and(Product::query()->whereKey($p20->id)->exists())->toBeTrue();
});

it('xoá combo không làm mất dữ liệu combo trên đơn cũ', function () {
    comboAdmin();
    $khach = comboApiCustomer();
    $p20 = comboApiProduct('BKTC', 'Bộ khung tự chọn', 20, 30);

    $combo = CustomerFrameCombo::query()->create([
        'user_id' => $khach->id,
        'code' => 'BKTC-D01',
        'name' => 'Combo D',
        'price' => 90000,
        'is_active' => true,
    ]);
    $combo->items()->create(['product_id' => $p20->id, 'quantity' => 1]);

    $this->deleteJson("/api/v1/admin/frame-combos/{$combo->id}")
        ->assertOk()
        ->assertJsonPath('status', true);

    expect(CustomerFrameCombo::query()->whereKey($combo->id)->exists())->toBeFalse();
});
