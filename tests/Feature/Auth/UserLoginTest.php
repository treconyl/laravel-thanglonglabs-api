<?php

use App\Models\User;
use App\Notifications\Auth\PasswordResetNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

it('logs in with email and password', function () {
    $user = User::query()->create([
        'name' => 'Email Login User',
        'username' => 'email-login-user',
        'email' => 'email-login@example.com',
        'phone' => '0900000001',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    $response = $this->postJson('/api/v1/user/login', [
        'login' => $user->email,
        'password' => 'password123',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.email', $user->email);
});

it('logs in with phone and password', function () {
    $user = User::query()->create([
        'name' => 'Phone Login User',
        'username' => 'phone-login-user',
        'email' => 'phone-login@example.com',
        'phone' => '0900000002',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    $response = $this->postJson('/api/v1/user/login', [
        'login' => $user->phone,
        'password' => 'password123',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.email', $user->email);
});

it('keeps existing sessions when the same user logs in from another device', function () {
    $user = User::query()->create([
        'name' => 'Multi Session User',
        'username' => 'multi-session-user',
        'email' => 'multi-session@example.com',
        'phone' => '0900000008',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    $firstResponse = $this->postJson('/api/v1/user/login', [
        'login' => $user->email,
        'password' => 'password123',
    ]);

    $secondResponse = $this->postJson('/api/v1/user/login', [
        'login' => $user->phone,
        'password' => 'password123',
    ]);

    $firstResponse->assertOk()->assertJsonPath('status', true);
    $secondResponse->assertOk()->assertJsonPath('status', true);

    expect($user->fresh()->tokens()->count())->toBe(2);
});

it('returns an error for incorrect password', function () {
    User::query()->create([
        'name' => 'Incorrect Password User',
        'username' => 'incorrect-password-user',
        'email' => 'incorrect-password@example.com',
        'phone' => '0900000003',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    $response = $this->postJson('/api/v1/user/login', [
        'login' => '0900000003',
        'password' => 'wrong-password',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Thông tin đăng nhập không đúng.');
});

it('returns an error for unknown phone number', function () {
    $response = $this->postJson('/api/v1/user/login', [
        'login' => '0900000099',
        'password' => 'password123',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Thông tin đăng nhập không đúng.');
});

it('returns verification email when phone login belongs to an unverified account', function () {
    $user = User::query()->create([
        'name' => 'Unverified Phone User',
        'username' => 'unverified-phone-user',
        'email' => 'unverified-phone@example.com',
        'phone' => '0900000004',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => null,
    ]);

    $response = $this->postJson('/api/v1/user/login', [
        'login' => $user->phone,
        'password' => 'password123',
    ]);

    $response->assertStatus(403)
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Email của bạn chưa được xác minh. Vui lòng kiểm tra hộp thư để lấy mã xác minh.')
        ->assertJsonPath('result.email', $user->email);
});

it('keeps inactive user login behavior unchanged', function () {
    $user = User::query()->create([
        'name' => 'Inactive User',
        'username' => 'inactive-user',
        'email' => 'inactive@example.com',
        'phone' => '0900000005',
        'password' => Hash::make('password123'),
        'status' => User::INACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    $response = $this->postJson('/api/v1/user/login', [
        'login' => $user->email,
        'password' => 'password123',
    ]);

    $response->assertStatus(403)
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Tài khoản của bạn đang bị tạm ngưng. Vui lòng liên hệ hỗ trợ.');
});

it('sets status to pending when a new user registers', function () {
    $response = $this->postJson('/api/v1/user/register', [
        'name' => 'Pending Register User',
        'shop_name' => 'Pending Shop',
        // MST bắt buộc từ 2026-08-17 — không có thì admin không xác thực được tài khoản.
        'tax_code' => '0123456789',
        'email' => 'pending-register@example.com',
        'phone' => '0900000010',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'agree' => true,
        'heard_from' => 'Facebook',
    ]);

    $response->assertOk()
        ->assertJsonPath('status', true);

    $this->assertDatabaseHas('users', [
        'email' => 'pending-register@example.com',
        'status' => User::PENDING,
        'tax_code' => '0123456789',
    ]);
});

it('blocks login for pending users', function () {
    $user = User::query()->create([
        'name' => 'Pending User',
        'username' => 'pending-user',
        'email' => 'pending@example.com',
        'phone' => '0900000011',
        'password' => Hash::make('password123'),
        'status' => User::PENDING,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    $response = $this->postJson('/api/v1/user/login', [
        'login' => $user->email,
        'password' => 'password123',
    ]);

    $response->assertStatus(403)
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Đăng ký của bạn đang chờ duyệt. Vui lòng chờ xác nhận.');
});

it('sends password reset link to active users', function () {
    Notification::fake();

    $user = User::query()->create([
        'name' => 'Active Reset User',
        'username' => 'active-reset-user',
        'email' => 'active-reset@example.com',
        'phone' => '0900000012',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    $response = $this->postJson('/api/v1/user/forgot-password', [
        'email' => $user->email,
    ]);

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('message', 'Đã gửi liên kết đặt lại mật khẩu đến email của bạn.');

    Notification::assertSentTo(
        $user,
        PasswordResetNotification::class
    );
});

it('does not send password reset link to non-active users', function ($status) {
    Notification::fake();

    $user = User::query()->create([
        'name' => 'NonActive Reset User',
        'username' => 'nonactive-reset-user',
        'email' => 'nonactive-reset@example.com',
        'phone' => '0900000013',
        'password' => Hash::make('password123'),
        'status' => $status,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    $response = $this->postJson('/api/v1/user/forgot-password', [
        'email' => $user->email,
    ]);

    // Returns success to prevent email enumeration, but doesn't send email
    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('message', 'Đã gửi liên kết đặt lại mật khẩu đến email của bạn.');

    Notification::assertNotSentTo(
        $user,
        PasswordResetNotification::class
    );
})->with([
    User::PENDING,
    User::INACTIVE,
    User::BANNED,
]);
