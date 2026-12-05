<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\User\Http\Controllers\AuthController;

uses(RefreshDatabase::class);

/**
 * Hai cổng đăng nhập phải tách bạch: tài khoản nhân viên KHÔNG vào được app khách,
 * tài khoản khách KHÔNG vào được trang quản trị.
 *
 * Đây là lỗi rò rỉ dữ liệu chứ không phải chuyện phân vai: mọi endpoint `/v1/user`
 * lọc đơn bằng `User::visibleOrderUserIds()`, hàm này trả `null` (= KHÔNG lọc) cho
 * tài khoản staff. Phiên khách của một tài khoản staff vì thế liệt kê đơn của TOÀN BỘ
 * khách hàng — đã xảy ra thật với the owner account (2 đơn của mình, danh sách
 * hiện 514 đơn của 110 khách).
 *
 * KHÔNG phải lỗi cookie: host của app khách và host của trang quản trị là hai host
 * khác nhau và cookie không khai báo `domain`, nên host-only, không dùng chéo được.
 */
function createLoginProbeUser(string $suffix, string $staffFlag): User
{
    return User::query()->create([
        'name' => 'Login Probe'.$suffix,
        'username' => 'login-probe'.$suffix,
        'email' => 'login-probe'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0918000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $staffFlag,
        'email_verified_at' => now(),
    ])->fresh();
}

it('chặn tài khoản nhân viên đăng nhập vào app khách', function () {
    $staff = createLoginProbeUser('-staff', User::IS_STAFF);

    $response = $this->postJson('/api/v1/user/login', [
        'login' => $staff->email,
        'password' => 'password123',
    ]);

    // Same answer as a wrong password: the customer app must not reveal staff emails.
    $response->assertStatus(422)
        ->assertJsonPath('status', false)
        ->assertJsonPath('code', 'credentials')
        ->assertJsonPath('message', 'Thông tin đăng nhập không đúng.');

    // Quan trọng hơn cả thông báo: KHÔNG được phát token nào.
    expect($staff->tokens()->count())->toBe(0);
});

it('vẫn cho khách thường đăng nhập app khách như cũ', function () {
    $customer = createLoginProbeUser('-customer', User::IS_USER);

    $this->postJson('/api/v1/user/login', [
        'login' => $customer->email,
        'password' => 'password123',
    ])->assertOk()->assertJsonPath('status', true);

    expect($customer->tokens()->count())->toBe(1);
});

it('chặn tài khoản khách đăng nhập trang quản trị', function () {
    $customer = createLoginProbeUser('-admin-side', User::IS_USER);

    $this->postJson('/api/v1/admin/login', [
        'email' => $customer->email,
        'password' => 'password123',
    ])->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Thông tin đăng nhập không đúng.');

    expect($customer->tokens()->count())->toBe(0);
});

it('khách đang chờ duyệt vào trang quản trị cũng chỉ nhận lỗi đăng nhập chung', function () {
    $customer = createLoginProbeUser('-admin-pending', User::IS_USER);
    $customer->forceFill(['status' => User::PENDING])->save();

    $this->postJson('/api/v1/admin/login', [
        'email' => $customer->email,
        'password' => 'password123',
    ])->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Thông tin đăng nhập không đúng.');
});

it('sai mật khẩu vẫn báo lỗi đăng nhập chung, không lộ đây là tài khoản nhân viên', function () {
    // Chốt staff đặt SAU khi kiểm mật khẩu — người không có mật khẩu không được
    // dò ra email nào là tài khoản nội bộ.
    $staff = createLoginProbeUser('-probe-leak', User::IS_STAFF);

    $this->postJson('/api/v1/user/login', [
        'login' => $staff->email,
        'password' => 'sai-mat-khau',
    ])->assertStatus(422)
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Thông tin đăng nhập không đúng.');
});

it('nhân viên chưa xác thực email cũng bị chặn, không rơi vào nhánh gửi lại OTP', function () {
    // Chốt staff phải đứng TRƯỚC nhánh email_verified_at: nếu đặt sau, tài khoản nhân
    // viên chưa verify sẽ được dẫn sang luồng "gửi lại mã xác thực" của app khách —
    // một đường vòng để tạo phiên khách mà chốt kia không nhìn thấy.
    $staff = createLoginProbeUser('-unverified', User::IS_STAFF);
    $staff->forceFill(['email_verified_at' => null])->save();

    $this->postJson('/api/v1/user/login', [
        'login' => $staff->email,
        'password' => 'password123',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'credentials')
        ->assertJsonPath('message', 'Thông tin đăng nhập không đúng.');

    expect($staff->tokens()->count())->toBe(0);
});

it('token khách cấp cho nhân viên TRƯỚC bản vá vẫn liệt kê đơn người khác — nên phải thu hồi', function () {
    // Chặn đăng nhập không làm token cũ hết hiệu lực. Test này chứng minh vì sao
    // bước thu hồi `personal_access_tokens` là bắt buộc chứ không phải dọn dẹp cho gọn.
    $staff = createLoginProbeUser('-legacy-token', User::IS_STAFF);
    $customer = createLoginProbeUser('-victim', User::IS_USER);

    Order::query()->create([
        'code' => 'ODVICTIM01',
        'user_id' => $customer->id,
        'status' => Order::STATUS_IN_PRODUCTION,
        'total_amount' => 100000,
    ]);

    Sanctum::actingAs($staff);

    $codes = collect($this->getJson('/api/v1/user/orders')->assertOk()->json('data') ?? [])
        ->pluck('code')
        ->all();

    // KHÔNG khẳng định đây là hành vi đúng — chỉ ghi nhận token cũ còn nguy hiểm.
    // Nếu sau này `visibleOrderUserIds()` được siết lại, đổi assert thành `not->toContain`.
    expect($codes)->toContain('ODVICTIM01');
});
