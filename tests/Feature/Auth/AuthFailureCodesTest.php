<?php

/**
 * Customer app contract: every sign-in / email OTP / password reset refusal carries a stable `code`
 * and a non-2xx status. The Vietnamese `message` is for display only.
 */

use App\Models\User;
use App\Notifications\Auth\VerifyEmailOtpNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

uses(RefreshDatabase::class);

function authCodeUser(array $overrides = []): User
{
    return User::query()->create([
        'name' => 'Auth Code User',
        'username' => 'auth-code-user',
        'email' => 'auth-code@example.com',
        'phone' => '0900111222',
        'password' => 'password123',
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        ...$overrides,
    ]);
}

it('codes every login refusal', function (array $overrides, string $password, int $status, string $code) {
    authCodeUser($overrides);

    $this->postJson('/api/v1/user/login', ['login' => 'auth-code@example.com', 'password' => $password])
        ->assertStatus($status)
        ->assertJsonPath('status', false)
        ->assertJsonPath('code', $code);
})->with([
    'wrong password' => [[], 'wrong-password', 422, 'credentials'],
    'staff account' => [['is_staff' => User::IS_STAFF], 'password123', 422, 'credentials'],
    'unverified email' => [['email_verified_at' => null], 'password123', 403, 'unverified'],
    'pending approval' => [['status' => User::PENDING], 'password123', 403, 'pending'],
    'suspended' => [['status' => User::INACTIVE], 'password123', 403, 'locked'],
    'banned' => [['status' => User::BANNED], 'password123', 403, 'locked'],
]);

it('codes a validation failure as invalid and keeps the field errors', function (string $path, string $field) {
    $this->postJson($path, [])
        ->assertStatus(422)
        ->assertJsonPath('status', false)
        ->assertJsonPath('code', 'invalid')
        ->assertJsonValidationErrors($field);
})->with([
    ['/api/v1/user/login', 'login'],
    ['/api/v1/user/forgot-password', 'email'],
    ['/api/v1/user/reset-password', 'token'],
]);

it('codes a missing field or unknown email on verify and resend as invalid', function (string $path, array $payload) {
    $this->postJson($path, $payload)->assertStatus(422)->assertJsonPath('code', 'invalid');
})->with([
    ['/api/v1/user/email/verify', []],
    ['/api/v1/user/email/verify', ['email' => 'nobody@example.com', 'code' => '123456']],
    ['/api/v1/user/email/resend', []],
    ['/api/v1/user/email/resend', ['email' => 'nobody@example.com']],
]);

it('codes a wrong, expired and exhausted verification code', function (array $state, int $status, string $code) {
    $user = authCodeUser(['email_verified_at' => null]);
    $user->forceFill(['email_verification_code' => '111111', 'email_verification_expires_at' => now()->addMinutes(10), ...$state])->save();

    $this->postJson('/api/v1/user/email/verify', ['email' => $user->email, 'code' => '222222'])
        ->assertStatus($status)
        ->assertJsonPath('code', $code);
})->with([
    'wrong' => [[], 422, 'invalid'],
    'expired' => [['email_verification_expires_at' => '2000-01-01 00:00:00'], 422, 'expired'],
    'too many attempts' => [['email_verification_attempts' => 5], 429, 'rate_limited'],
]);

it('returns the seconds remaining on the resend cooldown', function () {
    Notification::fake();
    $this->freezeTime();
    $user = authCodeUser(['email_verified_at' => null]);

    $this->postJson('/api/v1/user/email/resend', ['email' => $user->email])->assertOk();
    $this->travel(45)->seconds();

    $this->postJson('/api/v1/user/email/resend', ['email' => $user->email])
        ->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')
        ->assertJsonPath('result.retry_after', 15)
        ->assertJsonPath('message', 'Vui lòng chờ 15 giây trước khi yêu cầu mã mới.');

    $this->travel(16)->seconds();
    $this->postJson('/api/v1/user/email/resend', ['email' => $user->email])->assertOk();
    Notification::assertSentToTimes($user, VerifyEmailOtpNotification::class, 2);
});

it('codes a bad reset token and an unknown reset email as invalid', function (string $email) {
    authCodeUser();

    $this->postJson('/api/v1/user/reset-password', [
        'email' => $email, 'token' => 'bad-token', 'password' => 'password456', 'password_confirmation' => 'password456',
    ])->assertStatus(422)->assertJsonPath('code', 'invalid');
})->with(['auth-code@example.com', 'nobody@example.com']);

it('codes a throttled password reset as rate_limited', function () {
    Password::shouldReceive('broker->reset')->andReturn(Password::RESET_THROTTLED);

    $this->postJson('/api/v1/user/reset-password', [
        'email' => 'auth-code@example.com', 'token' => 't', 'password' => 'password456', 'password_confirmation' => 'password456',
    ])->assertStatus(429)->assertJsonPath('code', 'rate_limited');
});
