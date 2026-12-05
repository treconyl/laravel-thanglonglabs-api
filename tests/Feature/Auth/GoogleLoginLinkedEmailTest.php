<?php

use App\Models\ActivityLog;
use App\Models\SocialAccount;
use App\Models\User;
use Google\Client as GoogleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Modules\User\Http\Controllers\SocialAuthController;

uses(RefreshDatabase::class);

/**
 * Đăng nhập Google tra liên kết `social_accounts` theo MÃ Google. Trước bản vá nó bỏ qua email
 * hoàn toàn, nên tài khoản tự tạo qua Google của khách A mà nhân viên sửa thành hồ sơ khách B
 * (đổi tên, đổi email) vẫn mở thẳng bằng Google của A — vụ 14/09/2026: khách vào nhầm tài khoản
 * người khác, đặt đơn, sửa hồ sơ, và lịch đồng bộ chép sai sang kế toán.
 *
 * Luật: liên kết có sẵn chỉ cho vào khi email Google trùng email tài khoản (không phân biệt hoa
 * thường) HOẶC nhân viên đã xác nhận liên kết (`linked_at`). Lệch thì chặn, KHÔNG tự dời liên kết.
 */
function googleLinkUser(string $suffix, string $email, array $overrides = []): User
{
    return User::query()->create(array_merge([
        'name' => 'Google Link '.$suffix,
        'username' => 'google-link-'.$suffix,
        'email' => $email,
        'phone' => fake()->unique()->numerify('0918222###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ], $overrides))->fresh();
}

function googleLink(User $owner, string $googleId, string $googleEmail, ?User $confirmedBy = null): SocialAccount
{
    return SocialAccount::query()->create([
        'user_id' => $owner->id,
        'provider' => 'google',
        'provider_id' => $googleId,
        'provider_email' => $googleEmail,
        'provider_name' => 'Google '.$googleId,
        'linked_at' => $confirmedBy ? now() : null,
        'linked_by_id' => $confirmedBy?->id,
    ]);
}

/** Google trả về tài khoản `$googleId` / `$googleEmail` ở bước callback web. */
function fakeGoogleCallbackUser(string $googleId, string $googleEmail): void
{
    $googleUser = (new SocialiteUser)->map([
        'id' => $googleId,
        'email' => $googleEmail,
        'name' => 'Google '.$googleId,
        'avatar' => 'https://lh3.googleusercontent.com/a/'.$googleId,
    ]);

    $driver = Mockery::mock(GoogleProvider::class);
    $driver->shouldReceive('stateless')->andReturnSelf();
    $driver->shouldReceive('redirectUrl')->andReturnSelf();
    $driver->shouldReceive('user')->andReturn($googleUser);

    Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
}

/**
 * Gọi callback web, trả về query của URL SPA mà API redirect tới (`token` hoặc `error` + `code`).
 * `$spaRedirect` đi qua cả `state` lẫn query (cả hai do client viết); đích luôn phải là FRONTEND_URL.
 */
function googleCallback($test, ?string $spaRedirect = null): array
{
    $spaRedirect ??= config('app.frontend_url');
    $state = base64_encode(json_encode(['spa_redirect' => $spaRedirect]));
    $location = (string) $test->get('/api/v1/user/social/google/callback?state='.urlencode($state).'&spa_redirect='.urlencode($spaRedirect))
        ->assertRedirect()
        ->headers->get('Location');

    expect($location)->toStartWith(config('app.frontend_url').'/api/common/social/callback?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query;
}

/** Google xác thực `id_token` của One Tap ra tài khoản `$googleId` / `$googleEmail`. */
function fakeGoogleIdToken(string $googleId, string $googleEmail): void
{
    config(['services.google.client_id' => 'test-client-id']);

    $client = Mockery::mock(GoogleClient::class);
    $client->shouldReceive('verifyIdToken')->andReturn([
        'sub' => $googleId,
        'email' => $googleEmail,
        'email_verified' => true,
        'name' => 'Google '.$googleId,
        'picture' => 'https://lh3.googleusercontent.com/a/'.$googleId,
    ]);

    app()->bind(GoogleClient::class, fn () => $client);
}

it('email Google trùng email tài khoản (khác hoa thường) thì vào như cũ, nhật ký ghi liên kết + email + token', function () {
    $customer = googleLinkUser('same', 'Khach.Hang@Gmail.com');
    $social = googleLink($customer, 'g-same', 'khach.hang@gmail.com');
    fakeGoogleCallbackUser('g-same', 'khach.hang@gmail.com');

    $query = googleCallback($this);

    expect($query)->toHaveKey('token')->not->toHaveKey('error')
        ->and($customer->tokens()->count())->toBe(1);

    $log = ActivityLog::query()->where('user_id', $customer->id)->where('action', 'Auth: Social Login')->sole();
    expect($log->metadata['social_account_id'])->toEqual($social->id)
        ->and($log->metadata['provider_email'])->toBe('khach.hang@gmail.com')
        ->and($log->metadata['token_id'])->toEqual($customer->tokens()->value('id'));
});

it('liên kết nằm ở tài khoản mang email KHÁC mà chưa xác nhận thì chặn: không token, không dời liên kết', function () {
    // Đúng vụ 14/09/2026: tài khoản A tự tạo qua Google X rồi bị sửa thành hồ sơ khách B.
    // Chủ Google X có tài khoản riêng mang đúng email X — cũng KHÔNG được tự nhảy sang đó.
    $linked = googleLinkUser('linked', 'khach-b@gmail.com');
    $owner = googleLinkUser('owner', 'khach-x@example.com');
    $social = googleLink($linked, 'g-x', 'khach-x@example.com');
    fakeGoogleCallbackUser('g-x', 'khach-x@example.com');

    $query = googleCallback($this);

    expect($query['error'] ?? null)->toBe(SocialAuthController::LINKED_EMAIL_MISMATCH_MESSAGE)
        ->and($query['code'] ?? null)->toBe('email_mismatch')
        ->and($query)->not->toHaveKey('token')
        ->and($linked->tokens()->count())->toBe(0)
        ->and($owner->tokens()->count())->toBe(0)
        ->and($social->fresh()->user_id)->toEqual($linked->id)
        ->and(ActivityLog::query()->where('action', 'Auth: Social Login')->count())->toBe(0);

    // Nhật ký hiện ở "Lịch sử hoạt động" của khách B ⇒ email của người bấm phải che bớt.
    $log = ActivityLog::query()->where('user_id', $linked->id)->where('action', 'Auth: Social Login Blocked')->sole();
    expect($log->metadata['social_account_id'])->toEqual($social->id)
        ->and($log->metadata['provider_email'])->toBe('kh***@example.com');
});

it('chặn cả khi CHƯA tài khoản nào khác mang email Google — lần vào nhầm đầu tiên của vụ 14/09', function () {
    // Chốt "chỉ chặn khi có tài khoản khác mang email Google" sẽ để lọt đúng ca này.
    $linked = googleLinkUser('first', 'khach-b2@gmail.com');
    googleLink($linked, 'g-first', 'khach-x2@example.com');
    fakeGoogleCallbackUser('g-first', 'khach-x2@example.com');

    $query = googleCallback($this);

    expect($query['error'] ?? null)->toBe(SocialAuthController::LINKED_EMAIL_MISMATCH_MESSAGE)
        ->and($linked->tokens()->count())->toBe(0)
        ->and(User::query()->where('email', 'khach-x2@example.com')->exists())->toBeFalse();
});

it('lệch email thì báo chặn TRƯỚC, không lộ trạng thái của tài khoản đang giữ liên kết', function () {
    $linked = googleLinkUser('banned', 'khach-b3@gmail.com', ['status' => User::BANNED]);
    googleLink($linked, 'g-banned', 'khach-x3@example.com');
    fakeGoogleCallbackUser('g-banned', 'khach-x3@example.com');

    expect(googleCallback($this)['error'] ?? null)->toBe(SocialAuthController::LINKED_EMAIL_MISMATCH_MESSAGE);
});

it('liên kết khác email mà cửa hàng ĐÃ xác nhận (linked_at) thì vẫn vào được', function () {
    $staff = googleLinkUser('confirm-staff', 'nhan-vien@example.com', ['is_staff' => User::IS_STAFF]);
    $customer = googleLinkUser('confirmed', 'tiem-anh@gmail.com');
    googleLink($customer, 'g-confirmed', 'studio-khac@gmail.com', $staff);
    fakeGoogleCallbackUser('g-confirmed', 'studio-khac@gmail.com');

    $query = googleCallback($this);

    expect($query)->toHaveKey('token')
        ->and($customer->tokens()->count())->toBe(1);
});

it('chưa có liên kết mà email Google trùng tài khoản thì nối liên kết + vào như cũ', function () {
    $customer = googleLinkUser('new-link', 'moi-lien-ket@gmail.com');
    fakeGoogleCallbackUser('g-new', 'moi-lien-ket@gmail.com');

    $query = googleCallback($this);

    expect($query)->toHaveKey('token')
        ->and(SocialAccount::query()->where('provider_id', 'g-new')->value('user_id'))->toEqual($customer->id)
        ->and($customer->tokens()->count())->toBe(1);
});

it('Google hoàn toàn mới vẫn tạo tài khoản CHỜ DUYỆT như cũ, không bị chốt email chặn nhầm', function () {
    fakeGoogleCallbackUser('g-fresh', 'hoan-toan-moi@gmail.com');

    $query = googleCallback($this);

    $created = User::query()->where('email', 'hoan-toan-moi@gmail.com')->sole();
    expect($created->status)->toBe(User::PENDING)
        ->and($query['error'] ?? null)->toBe('Đăng ký của bạn đang chờ duyệt. Vui lòng chờ xác nhận.')
        ->and($query['code'] ?? null)->toBe('pending')
        ->and(SocialAccount::query()->where('provider_id', 'g-fresh')->value('user_id'))->toEqual($created->id);
});

it('lỗi Google gửi kèm mã cố định để app khách hiện câu cố định, không hiện chữ trên URL', function (array $overrides, string $code) {
    $customer = googleLinkUser('code-'.$code, 'ma-'.$code.'@gmail.com', $overrides);
    googleLink($customer, 'g-code-'.$code, 'ma-'.$code.'@gmail.com');
    fakeGoogleCallbackUser('g-code-'.$code, 'ma-'.$code.'@gmail.com');

    $query = googleCallback($this);

    expect($query['code'] ?? null)->toBe($code)
        ->and($query['error'] ?? '')->not->toBe('')
        ->and($customer->tokens()->count())->toBe(0);
})->with([
    'chờ duyệt' => [['status' => User::PENDING], 'pending'],
    'tạm ngưng' => [['status' => User::INACTIVE], 'locked'],
    'bị khoá' => [['status' => User::BANNED], 'locked'],
    'nhân viên' => [['is_staff' => User::IS_STAFF], 'failed'],
]);

it('Google lỗi bất ngờ thì mã failed', function () {
    $driver = Mockery::mock(GoogleProvider::class);
    $driver->shouldReceive('stateless')->andReturnSelf();
    $driver->shouldReceive('redirectUrl')->andReturnSelf();
    $driver->shouldReceive('user')->andThrow(new RuntimeException('boom'));
    Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

    expect(googleCallback($this)['code'] ?? null)->toBe('failed');
});

/** Đích do client viết (`spa_redirect` / `state`): chỉ FRONTEND_URL được nhận token. */
dataset('spa_redirect lạ', [
    'https://app.example.test.evil.com',
    'https://evil.com/?x=https://app.example.test',
    '//evil.com',
    'https://app.example.test@evil.com',
    'javascript:alert(1)',
    'https:\\\\evil.com',
    'https://app.example.test\\@evil.com',
    'http://app.example.test',
    'https://app.example.test:8443',
]);

it('token chỉ về FRONTEND_URL, spa_redirect lạ ở callback bị bỏ qua', function (string $spaRedirect) {
    $customer = googleLinkUser('redir-'.md5($spaRedirect), 'redir-'.md5($spaRedirect).'@gmail.com');
    fakeGoogleCallbackUser('g-redir-'.md5($spaRedirect), $customer->email);

    // googleCallback() khẳng định Location bắt đầu bằng FRONTEND_URL.
    expect(googleCallback($this, $spaRedirect))->toHaveKey('token');
})->with('spa_redirect lạ');

it('FRONTEND_URL đúng thì nhận token như cũ', function () {
    expect(config('app.frontend_url'))->toBe('https://app.example.test');
    $customer = googleLinkUser('redir-ok', 'redir-ok@gmail.com');
    fakeGoogleCallbackUser('g-redir-ok', 'redir-ok@gmail.com');

    expect(googleCallback($this, 'https://app.example.test'))->toHaveKey('token');
});

it('bước sang Google không mang spa_redirect lạ đi theo', function (string $spaRedirect) {
    config(['services.google.client_id' => 'test-client-id', 'services.google.client_secret' => 'x', 'services.google.redirect' => 'https://api.example.test/api/v1/user/social/google/callback']);

    $location = (string) $this->get('/api/v1/user/social/google?spa_redirect='.urlencode($spaRedirect))
        ->assertRedirect()
        ->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect(parse_url($location, PHP_URL_HOST))->toBe('accounts.google.com')
        ->and(urldecode($location).base64_decode((string) ($query['state'] ?? '')))->not->toContain('evil.com');
})->with(['https://evil.com', 'https://app.example.test.evil.com', '//evil.com']);

it('One Tap cũng chặn liên kết lệch email chưa xác nhận', function () {
    $linked = googleLinkUser('onetap-linked', 'khach-b4@gmail.com');
    googleLink($linked, 'g-onetap', 'khach-x4@example.com');
    fakeGoogleIdToken('g-onetap', 'khach-x4@example.com');

    $this->postJson('/api/v1/user/social/google-onetap', ['id_token' => 'fake'])
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', SocialAuthController::LINKED_EMAIL_MISMATCH_MESSAGE);

    expect($linked->tokens()->count())->toBe(0);
});

it('One Tap email trùng thì vào như cũ', function () {
    $customer = googleLinkUser('onetap-ok', 'onetap@gmail.com');
    googleLink($customer, 'g-onetap-ok', 'onetap@gmail.com');
    fakeGoogleIdToken('g-onetap-ok', 'OneTap@Gmail.com');

    $this->postJson('/api/v1/user/social/google-onetap', ['id_token' => 'fake'])
        ->assertOk()
        ->assertJsonPath('status', true);

    expect($customer->tokens()->count())->toBe(1);
});
