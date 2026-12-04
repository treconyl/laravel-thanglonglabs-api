<?php

/**
 * CHÍNH SÁCH KHÁCH HÀNG — hộp chính sách trên hồ sơ khách + cột/bộ lọc ở danh sách khách
 * admin (khách chốt 13/09/2026). Giai đoạn này có hai chính sách: % điều chỉnh giá và
 * "thanh toán trước khi sản xuất".
 *
 * Bốn điều được khoá ở đây:
 *
 *  1. Đọc/ghi qua `customer/{user}/policy`. Sửa đòi `update-customer` vì đổi % là đổi GIÁ
 *     mọi đơn khách đặt từ lúc đó; token khách gọi thẳng cũng bị chặn.
 *  2. Chính sách thuộc TÀI KHOẢN CHỦ — tài khoản phụ (nhân viên của shop) thừa hưởng, không
 *     có chính sách riêng và không sửa riêng được.
 *  3. Form hồ sơ khách (`PUT customer/{id}`) KHÔNG ghi được hai cột này.
 *  4. Cột + bộ lọc danh sách khách so theo chính sách ĐANG ÁP — dòng nhân viên theo chủ.
 */

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Khách (chủ shop), hoặc tài khoản phụ của `$owner` nếu truyền vào. */
function cpeCustomer(string $suffix, ?User $owner = null): User
{
    return User::query()->create([
        'parent_user_id' => $owner?->id,
        'name' => 'Khach '.$suffix,
        'shop_name' => $owner ? null : 'Shop '.$suffix,
        'username' => 'cpe-'.$suffix,
        'email' => 'cpe-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0941000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ])->fresh();
}

/**
 * Nhân sự nội bộ mang ĐÚNG các quyền truyền vào (rỗng = nhân sự không được gán quyền nào).
 *
 * @param  array<int, string>  $permissionKeys
 */
function cpeStaff(string $suffix, array $permissionKeys = []): User
{
    $staff = User::query()->create([
        'name' => 'Nhan su '.$suffix,
        'username' => 'cpe-staff-'.$suffix,
        'email' => 'cpe-staff-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0942000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);

    if ($permissionKeys !== []) {
        $role = Role::query()->create(['name' => 'Role '.$suffix, 'description' => 'test']);
        foreach ($permissionKeys as $key) {
            $permission = Permission::query()->firstOrCreate(['key' => $key], ['name' => $key]);
            $role->permissions()->attach($permission->id);
        }
        $staff->roles()->attach($role->id);
    }

    return $staff->fresh();
}

/** Ghi thẳng chính sách (hai cột CỐ Ý không fillable). */
function cpeSetPolicy(User $customer, float $percent, bool $prepay): User
{
    $customer->forceFill([
        'price_adjustment' => $percent,
        'payment_before_production' => $prepay,
    ])->save();

    return $customer->fresh();
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Đọc / ghi
// ─────────────────────────────────────────────────────────────────────────────

it('khách mới mặc định 0% và không yêu cầu thanh toán trước', function () {
    $customer = cpeCustomer('macdinh');

    expect((float) $customer->price_adjustment)->toBe(0.0)
        ->and($customer->payment_before_production)->toBeFalse();

    Sanctum::actingAs(cpeStaff('xem', ['view-customer']));

    $response = $this->getJson("/api/v1/admin/customer/{$customer->id}/policy")
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.inherited', false)
        ->assertJsonPath('result.payment_before_production', false);

    expect((float) $response->json('result.price_adjustment'))->toBe(0.0);
});

it('lưu +20% và yêu cầu thanh toán trước khi sản xuất', function () {
    $customer = cpeCustomer('luu');

    Sanctum::actingAs(cpeStaff('sua', ['view-customer', 'update-customer']));

    $response = $this->putJson("/api/v1/admin/customer/{$customer->id}/policy", [
        'price_adjustment' => 20,
        'payment_before_production' => true,
    ])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.payment_before_production', true);

    expect((float) $response->json('result.price_adjustment'))->toBe(20.0);

    $fresh = $customer->fresh();
    expect((float) $fresh->price_adjustment)->toBe(20.0)
        ->and($fresh->payment_before_production)->toBeTrue();
});

it('nhận % lẻ tới 2 chữ số thập phân và đưa được về 0', function () {
    $customer = cpeSetPolicy(cpeCustomer('le'), 20, true);

    Sanctum::actingAs(cpeStaff('le', ['update-customer']));

    $this->putJson("/api/v1/admin/customer/{$customer->id}/policy", [
        'price_adjustment' => 12.5,
        'payment_before_production' => true,
    ])->assertOk()->assertJsonPath('status', true);

    expect((float) $customer->fresh()->price_adjustment)->toBe(12.5);

    $this->putJson("/api/v1/admin/customer/{$customer->id}/policy", [
        'price_adjustment' => 0,
        'payment_before_production' => false,
    ])->assertOk()->assertJsonPath('status', true);

    $fresh = $customer->fresh();
    expect((float) $fresh->price_adjustment)->toBe(0.0)
        ->and($fresh->payment_before_production)->toBeFalse();
});

it('từ chối dữ liệu không hợp lệ và giữ nguyên chính sách cũ', function (array $payload, string $field) {
    $customer = cpeCustomer('sai');

    Sanctum::actingAs(cpeStaff('sai', ['update-customer']));

    $this->putJson("/api/v1/admin/customer/{$customer->id}/policy", $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);

    $fresh = $customer->fresh();
    expect((float) $fresh->price_adjustment)->toBe(0.0)
        ->and($fresh->payment_before_production)->toBeFalse();
})->with([
    '% âm' => [['price_adjustment' => -5, 'payment_before_production' => false], 'price_adjustment'],
    'quá 100%' => [['price_adjustment' => 150, 'payment_before_production' => false], 'price_adjustment'],
    '3 chữ số thập phân' => [['price_adjustment' => 12.345, 'payment_before_production' => false], 'price_adjustment'],
    'chữ' => [['price_adjustment' => 'abc', 'payment_before_production' => false], 'price_adjustment'],
    'thiếu %' => [['payment_before_production' => true], 'price_adjustment'],
    'thiếu ô thanh toán trước' => [['price_adjustment' => 10], 'payment_before_production'],
]);

// ─────────────────────────────────────────────────────────────────────────────
// 2. Tài khoản phụ thừa hưởng chính sách của chủ
// ─────────────────────────────────────────────────────────────────────────────

it('tài khoản nhân viên của shop xem được chính sách thừa hưởng nhưng không sửa riêng được', function () {
    $owner = cpeSetPolicy(cpeCustomer('chu'), 20, true);
    $member = cpeCustomer('nv', $owner);

    Sanctum::actingAs(cpeStaff('sub', ['view-customer', 'update-customer']));

    $get = $this->getJson("/api/v1/admin/customer/{$member->id}/policy")
        ->assertOk()
        ->assertJsonPath('result.inherited', true)
        ->assertJsonPath('result.owner.id', $owner->id)
        ->assertJsonPath('result.payment_before_production', true);

    expect((float) $get->json('result.price_adjustment'))->toBe(20.0);

    $this->putJson("/api/v1/admin/customer/{$member->id}/policy", [
        'price_adjustment' => 0,
        'payment_before_production' => false,
    ])->assertOk()->assertJsonPath('status', false);

    // Không chỗ nào bị ghi: cả dòng nhân viên lẫn dòng chủ.
    $memberFresh = $member->fresh();
    $ownerFresh = $owner->fresh();
    expect((float) $memberFresh->price_adjustment)->toBe(0.0)
        ->and($memberFresh->payment_before_production)->toBeFalse()
        ->and((float) $ownerFresh->price_adjustment)->toBe(20.0)
        ->and($ownerFresh->payment_before_production)->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Quyền
// ─────────────────────────────────────────────────────────────────────────────

it('nhân sự không có quyền xem khách bị chặn 403', function () {
    $customer = cpeCustomer('403-xem');

    Sanctum::actingAs(cpeStaff('403-xem'));

    $this->getJson("/api/v1/admin/customer/{$customer->id}/policy")->assertForbidden();
});

it('chỉ có quyền XEM khách thì không sửa được chính sách (403)', function () {
    $customer = cpeCustomer('403-sua');

    Sanctum::actingAs(cpeStaff('403-sua', ['view-customer']));

    $this->putJson("/api/v1/admin/customer/{$customer->id}/policy", [
        'price_adjustment' => 20,
        'payment_before_production' => true,
    ])->assertForbidden();

    expect((float) $customer->fresh()->price_adjustment)->toBe(0.0);
});

it('tài khoản khách gọi thẳng endpoint chính sách bị chặn 403 — kể cả tự sửa cho mình', function () {
    $customer = cpeSetPolicy(cpeCustomer('403-khach'), 20, true);

    Sanctum::actingAs($customer);

    $this->getJson("/api/v1/admin/customer/{$customer->id}/policy")->assertForbidden();
    $this->putJson("/api/v1/admin/customer/{$customer->id}/policy", [
        'price_adjustment' => 0,
        'payment_before_production' => false,
    ])->assertForbidden();

    $fresh = $customer->fresh();
    expect((float) $fresh->price_adjustment)->toBe(20.0)
        ->and($fresh->payment_before_production)->toBeTrue();
});

it('form hồ sơ khách không ghi được chính sách (không mass-assign)', function () {
    $customer = cpeCustomer('hoso');

    Sanctum::actingAs(cpeStaff('hoso', ['update-customer']));

    $this->putJson("/api/v1/admin/customer/{$customer->id}", [
        'name' => 'Khach hoso',
        'shop_name' => 'Shop hoso',
        'email' => 'cpe-hoso@example.com',
        'status' => User::ACTIVE,
        'price_adjustment' => 50,
        'payment_before_production' => true,
    ])->assertOk()->assertJsonPath('status', true);

    $fresh = $customer->fresh();
    expect((float) $fresh->price_adjustment)->toBe(0.0)
        ->and($fresh->payment_before_production)->toBeFalse();
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Danh sách khách: cột + bộ lọc
// ─────────────────────────────────────────────────────────────────────────────

it('danh sách khách trả cột Điều chỉnh giá / Thanh toán trước, dòng nhân viên theo chủ', function () {
    $plain = cpeCustomer('ds-thuong');
    $owner = cpeSetPolicy(cpeCustomer('ds-chinhsach'), 20, true);
    $member = cpeCustomer('ds-nhanvien', $owner);

    Sanctum::actingAs(cpeStaff('ds', ['view-customer']));

    $rows = collect($this->getJson('/api/v1/admin/customer?per_page=50')->assertOk()->json('data'))
        ->keyBy('id');

    expect((float) $rows[$plain->id]['price_adjustment'])->toBe(0.0)
        ->and($rows[$plain->id]['payment_before_production'])->toBeFalse()
        ->and($rows[$plain->id]['policy_inherited'])->toBeFalse()
        ->and((float) $rows[$owner->id]['price_adjustment'])->toBe(20.0)
        ->and($rows[$owner->id]['payment_before_production'])->toBeTrue()
        ->and($rows[$owner->id]['policy_inherited'])->toBeFalse()
        ->and((float) $rows[$member->id]['price_adjustment'])->toBe(20.0)
        ->and($rows[$member->id]['payment_before_production'])->toBeTrue()
        ->and($rows[$member->id]['policy_inherited'])->toBeTrue();
});

it('lọc danh sách khách theo chính sách đang áp — nhân viên đi theo chủ', function () {
    $plain = cpeCustomer('loc-thuong');
    $adjustedOnly = cpeSetPolicy(cpeCustomer('loc-gia'), 15, false);
    $prepayOnly = cpeSetPolicy(cpeCustomer('loc-tien'), 0, true);
    $both = cpeSetPolicy(cpeCustomer('loc-cahai'), 20, true);
    $bothMember = cpeCustomer('loc-nv', $both);

    Sanctum::actingAs(cpeStaff('loc', ['view-customer']));

    $ids = fn (string $query): array => collect(
        $this->getJson('/api/v1/admin/customer?per_page=50&'.$query)->assertOk()->json('data')
    )->pluck('id')->all();

    $everyone = [$plain->id, $adjustedOnly->id, $prepayOnly->id, $both->id, $bothMember->id];

    expect($ids('price_adjustment=adjusted'))->toEqualCanonicalizing([$adjustedOnly->id, $both->id, $bothMember->id])
        ->and($ids('price_adjustment=default'))->toEqualCanonicalizing([$plain->id, $prepayOnly->id])
        ->and($ids('payment_before_production=1'))->toEqualCanonicalizing([$prepayOnly->id, $both->id, $bothMember->id])
        ->and($ids('payment_before_production=0'))->toEqualCanonicalizing([$plain->id, $adjustedOnly->id])
        ->and($ids('price_adjustment=adjusted&payment_before_production=1'))->toEqualCanonicalizing([$both->id, $bothMember->id])
        // Giá trị lạ ("Tất cả" của ô chọn) = không lọc.
        ->and($ids('price_adjustment=all&payment_before_production='))->toEqualCanonicalizing($everyone)
        ->and($ids('keywords='))->toEqualCanonicalizing($everyone);
});

it('danh sách nhân viên do CHỦ SHOP xem không lộ chính sách giá', function () {
    $owner = cpeSetPolicy(cpeCustomer('team-chu'), 20, true);
    cpeCustomer('team-nv', $owner);

    Sanctum::actingAs($owner);

    $response = $this->getJson('/api/v1/user/team-members')->assertOk();

    expect($response->getContent())->not->toContain('price_adjustment')
        ->and($response->getContent())->not->toContain('payment_before_production');
});
