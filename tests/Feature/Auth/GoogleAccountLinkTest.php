<?php

use App\Models\SocialAccount;
use App\Models\User;
use Google\Client as GoogleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\Sanctum;
use Modules\User\Http\Controllers\SocialAuthController;

uses(RefreshDatabase::class);

/**
 * Khách đã đăng nhập tự liên kết / gỡ Google ở trang hồ sơ. Liên kết tường minh (`linked_at`) là thứ
 * khiến đăng nhập Google sau đó vào được dù email Google khác email tài khoản; chốt lệch email của
 * vụ 14/09/2026 vẫn phải chặn mọi liên kết CHƯA được xác nhận.
 */
function glUser(string $suffix, string $email, array $overrides = []): User
{
    return User::query()->create(array_merge([
        'name' => 'GL '.$suffix,
        'username' => 'gl-'.$suffix,
        'email' => $email,
        'phone' => fake()->unique()->numerify('0918333###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ], $overrides))->fresh();
}

/** Google xác thực `id_token` ra `$sub` / `$email`; không đụng mạng. */
function glFakeGoogle(string $sub, string $email, bool $verified = true): void
{
    config(['services.google.client_id' => 'test-client-id']);

    $client = Mockery::mock(GoogleClient::class);
    $client->shouldReceive('verifyIdToken')->andReturn([
        'sub' => $sub,
        'email' => $email,
        'email_verified' => $verified,
        'name' => 'Google '.$sub,
        'picture' => 'https://lh3.googleusercontent.com/a/'.$sub,
    ]);

    app()->bind(GoogleClient::class, fn () => $client);
}

function glLink($test, User $user, string $sub = 'g-1', string $email = 'Studio.Khac@Gmail.com')
{
    glFakeGoogle($sub, $email);
    Sanctum::actingAs($user);

    return $test->postJson('/api/v1/user/social-accounts/google', ['id_token' => 'fake']);
}

it('liên kết Google khác email: 201, ghi linked_at + linked_by_id, email che bớt, không lộ token', function () {
    $user = glUser('ok', 'khach@example.com');

    $res = glLink($this, $user)->assertCreated()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.provider', 'google')
        ->assertJsonPath('result.provider_email', 'st***@gmail.com');

    expect($res->getContent())->not->toContain('studio.khac@gmail.com');
    $social = SocialAccount::query()->where('provider_id', 'g-1')->sole();
    expect($social->user_id)->toEqual($user->id)
        ->and($social->linked_at)->not->toBeNull()
        ->and($social->linked_by_id)->toEqual($user->id)
        ->and($social->provider_email)->toBe('studio.khac@gmail.com');
});

it('liên kết lại Google đã nối sẵn vào chính mình (tự tạo, chưa xác nhận) thì 200 và đóng dấu xác nhận', function () {
    $user = glUser('again', 'khach-again@example.com');
    SocialAccount::query()->create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'g-1', 'provider_email' => 'khach-again@example.com']);

    glLink($this, $user, 'g-1', 'khach-again@example.com')->assertOk();

    expect(SocialAccount::query()->where('provider_id', 'g-1')->sole()->linked_at)->not->toBeNull();
});

it('Google đã liên kết với khách khác thì 409 và giữ nguyên liên kết cũ', function () {
    $owner = glUser('owner', 'owner@example.com');
    $other = glUser('other', 'other@example.com');
    $social = SocialAccount::query()->create(['user_id' => $owner->id, 'provider' => 'google', 'provider_id' => 'g-1', 'provider_email' => 'x@gmail.com']);

    glLink($this, $other)->assertStatus(409)->assertJsonPath('status', false);

    expect($social->fresh()->user_id)->toEqual($owner->id)
        ->and($other->socialAccounts()->count())->toBe(0);
});

it('đã có Google KHÁC gắn vào tài khoản thì 409, phải gỡ trước', function () {
    $user = glUser('two', 'two@example.com');
    SocialAccount::query()->create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'g-old', 'provider_email' => 'old@gmail.com']);

    glLink($this, $user, 'g-new')->assertStatus(409);

    expect($user->socialAccounts()->pluck('provider_id')->all())->toBe(['g-old']);
});

it('email Google chưa xác minh thì 422, không tạo liên kết', function () {
    $user = glUser('unverified', 'unverified@example.com');
    glFakeGoogle('g-1', 'a@gmail.com', verified: false);
    Sanctum::actingAs($user);

    $this->postJson('/api/v1/user/social-accounts/google', ['id_token' => 'fake'])->assertStatus(422);

    expect(SocialAccount::query()->count())->toBe(0);
});

it('thiếu id_token hoặc token sai thì 422', function () {
    $user = glUser('bad', 'bad@example.com');
    config(['services.google.client_id' => 'test-client-id']);
    Sanctum::actingAs($user);

    $this->postJson('/api/v1/user/social-accounts/google')->assertStatus(422);

    $client = Mockery::mock(GoogleClient::class);
    $client->shouldReceive('verifyIdToken')->andReturn(false);
    app()->bind(GoogleClient::class, fn () => $client);
    $this->postJson('/api/v1/user/social-accounts/google', ['id_token' => 'x'])->assertStatus(422);

    expect(SocialAccount::query()->count())->toBe(0);
});

it('chưa đăng nhập thì cả ba endpoint trả 401', function () {
    $this->getJson('/api/v1/user/social-accounts')->assertUnauthorized();
    $this->postJson('/api/v1/user/social-accounts/google', ['id_token' => 'x'])->assertUnauthorized();
    $this->deleteJson('/api/v1/user/social-accounts/google')->assertUnauthorized();
});

it('GET trả provider + email che bớt + has_password, chỉ của chính mình, không có token/id', function () {
    $user = glUser('list', 'list@example.com');
    $other = glUser('list-other', 'list-other@example.com');
    SocialAccount::query()->create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'g-secret-id', 'provider_email' => 'nguyenvana@gmail.com']);
    SocialAccount::query()->create(['user_id' => $other->id, 'provider' => 'google', 'provider_id' => 'g-2', 'provider_email' => 'khac@gmail.com']);
    Sanctum::actingAs($user);

    $res = $this->getJson('/api/v1/user/social-accounts')->assertOk()
        ->assertJsonCount(1, 'result.accounts')
        ->assertJsonPath('result.accounts.0.provider', 'google')
        ->assertJsonPath('result.accounts.0.provider_email', 'ng***@gmail.com')
        ->assertJsonPath('result.has_password', true);

    expect($res->getContent())->not->toContain('g-secret-id')->not->toContain('nguyenvana');
});

it('gỡ Google: 200 và xoá liên kết', function () {
    $user = glUser('unlink', 'unlink@example.com');
    SocialAccount::query()->create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'g-1', 'provider_email' => 'a@gmail.com']);
    Sanctum::actingAs($user);

    $this->deleteJson('/api/v1/user/social-accounts/google')->assertOk()->assertJsonPath('status', true);

    expect($user->socialAccounts()->count())->toBe(0);
});

it('gỡ Google khi chưa liên kết thì 404', function () {
    Sanctum::actingAs(glUser('none', 'none@example.com'));

    $this->deleteJson('/api/v1/user/social-accounts/google')->assertNotFound();
});

it('gỡ Google khi chưa có mật khẩu thật thì 422 và giữ liên kết; đặt mật khẩu xong thì gỡ được', function () {
    // Tài khoản tạo hẳn qua Google: mật khẩu ngẫu nhiên, khách không biết.
    glFakeGoogle('g-born', 'born@gmail.com');
    $this->postJson('/api/v1/user/social/google-onetap', ['id_token' => 'fake'])->assertOk();
    $user = User::query()->where('email', 'born@gmail.com')->sole();
    $user->forceFill(['status' => User::ACTIVE])->save();
    expect($user->password_set_at)->toBeNull();
    Sanctum::actingAs($user);

    $this->deleteJson('/api/v1/user/social-accounts/google')->assertStatus(422)->assertJsonPath('status', false);
    expect($user->socialAccounts()->count())->toBe(1);

    // change-password đòi mật khẩu hiện tại (khách Google không biết) nên đường đặt mật khẩu là "quên mật khẩu".
    $this->postJson('/api/v1/user/reset-password', [
        'email' => $user->email,
        'token' => Password::createToken($user),
        'password' => 'Matkhau-moi-123',
        'password_confirmation' => 'Matkhau-moi-123',
    ])->assertOk()->assertJsonPath('status', true);
    expect($user->fresh()->password_set_at)->not->toBeNull();
    Sanctum::actingAs($user->fresh());

    $this->deleteJson('/api/v1/user/social-accounts/google')->assertOk();
    expect($user->socialAccounts()->count())->toBe(0);
});

it('sau khi liên kết tường minh, đăng nhập Google vào đúng tài khoản dù email khác', function () {
    $user = glUser('login', 'khach-login@example.com');
    glLink($this, $user, 'g-1', 'studio.khac@gmail.com')->assertCreated();
    app('auth')->forgetGuards();

    glFakeGoogle('g-1', 'studio.khac@gmail.com');
    $this->postJson('/api/v1/user/social/google-onetap', ['id_token' => 'fake'])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.email', 'khach-login@example.com');

    expect($user->tokens()->count())->toBe(1);
});

it('chốt 14/09 vẫn chặn liên kết CHƯA xác nhận lệch email', function () {
    $user = glUser('guard', 'khach-b@example.com');
    SocialAccount::query()->create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'g-x', 'provider_email' => 'khach-x@example.com']);
    glFakeGoogle('g-x', 'khach-x@example.com');

    $this->postJson('/api/v1/user/social/google-onetap', ['id_token' => 'fake'])
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', SocialAuthController::LINKED_EMAIL_MISMATCH_MESSAGE);

    expect($user->tokens()->count())->toBe(0);
});
