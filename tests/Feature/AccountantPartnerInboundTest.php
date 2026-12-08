<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/**
 * Cửa NHẬN đối tượng do bên kế toán đẩy sang — chiều ngược của `customer:push-accountant`.
 *
 * Khoá khớp hai bên là `users.customer_code` ↔ `partners.code`. Ba thứ phải đúng:
 * 1. token FAIL-CLOSED (endpoint này TẠO tài khoản, không có auth nào khác đứng trước);
 * 2. không bao giờ đẻ tài khoản thứ hai cho cùng một cửa hàng;
 * 3. không đè dữ liệu khách tự khai — chỉ điền ô trống.
 */
const INBOUND_TOKEN = 'secret-hai-chieu';

beforeEach(function () {
    config([
        'services.accountant_sync.inbound_token' => INBOUND_TOKEN,
        'services.accountant_sync.inbound_token_header' => 'X-WORKSHOP-TOKEN',
    ]);
});

/**
 * `users.username`/`email` là NOT NULL + UNIQUE mà factory không điền — dựng tay như các test
 * khác trong repo (`taxCodeCustomer`).
 *
 * @param  array<string, mixed>  $overrides
 */
function inboundCustomer(string $suffix, array $overrides = []): User
{
    return User::forceCreate(array_merge([
        'name' => 'Studio '.$suffix,
        'username' => 'studio-'.$suffix,
        'email' => 'studio-'.$suffix.'@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'shop_name' => 'Studio '.$suffix,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $payload
 */
function postPartners(array $payload, ?string $token = INBOUND_TOKEN): TestResponse
{
    return test()->postJson(
        route('api.accountant-partner'),
        $payload,
        $token === null ? [] : ['X-WORKSHOP-TOKEN' => $token]
    );
}

it('TỪ CHỐI khi chưa cấu hình token — không được fail-open', function () {
    config(['services.accountant_sync.inbound_token' => '']);

    postPartners(['partners' => [['code' => '24042', 'name' => 'X']]], 'bat-ky-thu-gi')
        ->assertForbidden();
});

it('TỪ CHỐI khi token sai', function () {
    postPartners(['partners' => [['code' => '24042', 'name' => 'X']]], 'sai-be-bet')
        ->assertForbidden();
});

it('dựng hồ sơ khách mới từ đối tượng kế toán', function () {
    postPartners(['partners' => [[
        'code' => '24042',
        'name' => 'STUDIO MẪU A',
        'phone' => '0901234567',
        'address' => '123 Nguyễn Trãi',
        'tax_code' => '0101234567',
    ]]])->assertOk()->assertJsonPath('status', true);

    $user = User::where('customer_code', '24042')->first();

    expect($user)->not->toBeNull()
        ->and($user->name)->toBe('STUDIO MẪU A')
        ->and($user->shop_name)->toBe('STUDIO MẪU A')
        ->and($user->phone)->toBe('0901234567')
        ->and($user->tax_code)->toBe('0101234567')
        ->and($user->is_staff)->toBe(User::IS_USER)
        ->and($user->status)->toBe(User::ACTIVE)
        // Email/username tự sinh để thoả NOT NULL + UNIQUE, không bay tới hộp thư thật của ai.
        ->and($user->email)->toContain('@ketoan.'.config('brand.email_domain'))
        ->and($user->addresses()->count())->toBe(1);
});

it('gọi lại lần nữa KHÔNG đẻ tài khoản thứ hai', function () {
    $payload = ['partners' => [['code' => '24042', 'name' => 'STUDIO MẪU A', 'phone' => '0901234567']]];

    postPartners($payload)->assertOk();
    postPartners($payload)->assertOk()->assertJsonPath('result.unchanged', ['24042']);

    expect(User::where('customer_code', '24042')->count())->toBe(1);
});

it('khách đã có tài khoản nhưng chưa gắn mã thì GẮN MÃ, không tạo mới', function () {
    $existing = inboundCustomer('chua-ma', ['phone' => '0901234567', 'customer_code' => null]);

    postPartners(['partners' => [['code' => '24042', 'name' => 'TÊN BÊN KẾ TOÁN', 'phone' => '0901234567']]])
        ->assertOk()
        ->assertJsonPath('result.updated', ['24042']);

    // KHÔNG có khách thứ hai.
    expect(User::where('is_staff', User::IS_USER)->count())->toBe(1)
        ->and($existing->fresh()->customer_code)->toBe('24042')
        // Tên khách tự khai KHÔNG bị đè bằng tên trong danh mục kế toán.
        ->and($existing->fresh()->name)->not->toBe('TÊN BÊN KẾ TOÁN');
});

it('bỏ qua khi SĐT đã thuộc một khách mang mã khác', function () {
    inboundCustomer('ma-khac', ['phone' => '0901234567', 'customer_code' => '999999']);

    postPartners(['partners' => [['code' => '24042', 'name' => 'X', 'phone' => '0901234567']]])
        ->assertOk()
        ->assertJsonPath('result.skipped', ['24042']);

    expect(User::where('customer_code', '24042')->exists())->toBeFalse();
});

it('create_if_missing = false thì chỉ đồng bộ, không dựng hồ sơ mới', function () {
    postPartners([
        'partners' => [['code' => '24042', 'name' => 'X']],
        'create_if_missing' => false,
    ])->assertOk()->assertJsonPath('result.skipped', ['24042']);

    expect(User::where('customer_code', '24042')->exists())->toBeFalse();
});

it('bỏ qua mã số thuế sai khuôn thay vì rớt cả đối tượng', function () {
    postPartners(['partners' => [['code' => '24042', 'name' => 'X', 'tax_code' => '123']]])
        ->assertOk();

    $user = User::where('customer_code', '24042')->first();

    expect($user)->not->toBeNull()
        ->and($user->tax_code)->toBeNull();
});

it('mã tự gán KH-{id} nhường cho mã kế toán khai, khớp theo SĐT', function () {
    $existing = inboundCustomer('ma-tu-gan', ['phone' => '0901234567']);
    expect($existing->customer_code)->toBe('KH-'.$existing->id);

    postPartners(['partners' => [['code' => '24042', 'name' => 'STUDIO', 'phone' => '0901234567']]])->assertOk();

    expect($existing->fresh()->customer_code)->toBe('24042');
});

it('không gắn mã cho tài khoản phụ khớp theo SĐT', function () {
    $owner = inboundCustomer('chu-shop', ['phone' => '0901111111']);
    $staff = inboundCustomer('nhan-vien', ['phone' => '0902222222', 'parent_user_id' => $owner->id]);

    postPartners(['partners' => [['code' => '24043', 'name' => 'STUDIO', 'phone' => '0902222222']]])->assertOk();

    expect($staff->fresh()->customer_code)->toBeNull()
        ->and(User::where('customer_code', '24043')->exists())->toBeFalse();
});
