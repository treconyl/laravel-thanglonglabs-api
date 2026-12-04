<?php

use App\Models\User;
use Google\Client as GoogleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** The API speaks Vietnamese only (owner decision 2026-12-04): no English message may reach the apps. */
function vnUser(): User
{
    return User::query()->create([
        'name' => 'VN',
        'username' => 'vn-only',
        'email' => 'vn-only@example.com',
        'phone' => '0918555001',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

it('pins the locale to vi and has no code that switches it per request', function () {
    expect(config('app.locale'))->toBe('vi')->and(config('app.fallback_locale'))->toBe('vi');

    // The old switch skipped console runs, so a request-level test cannot see it: scan the source instead.
    $hits = [];
    foreach ([app_path(), base_path('Modules'), base_path('bootstrap'), base_path('routes')] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/setLocale\(|Accept-Language/i', (string) file_get_contents($file->getPathname()))) {
                $hits[] = $file->getPathname();
            }
        }
    }

    expect($hits)->toBe([]);
});

it('answers the Google link error path in Vietnamese', function () {
    config(['services.google.client_id' => 'test-client-id']);
    $client = Mockery::mock(GoogleClient::class);
    $client->shouldReceive('verifyIdToken')->andReturn(['sub' => 'g-1', 'email' => 'a@gmail.com', 'email_verified' => false]);
    app()->bind(GoogleClient::class, fn () => $client);
    Sanctum::actingAs(vnUser());

    $this->withHeader('Accept-Language', 'en')->postJson('/api/v1/user/social-accounts/google', ['id_token' => 'fake'])
        ->assertJsonPath('message', 'Email của tài khoản Google chưa được xác minh.');
});

it('answers a built-in validation 422 in Vietnamese', function () {
    Sanctum::actingAs(vnUser());

    $res = $this->withHeader('Accept-Language', 'en')->postJson('/api/v1/user/tickets', [])->assertStatus(422);

    expect($res->json('errors.subject.0'))->toBe('Vui lòng nhập Chủ đề.');
});

it('swaps the framework English error texts for Vietnamese but answers 401 in Vietnamese too', function () {
    $this->getJson('/api/v1/user/orders/999999/does-not-exist')->assertNotFound()
        ->assertJsonPath('message', 'Không tìm thấy dữ liệu.');

    $this->getJson('/api/v1/user/addresses')->assertUnauthorized()
        ->assertJsonPath('message', 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.');

    // Hand-written 401 (public route, no auth middleware).
    $this->postJson('/api/admin/orders/counter-note')->assertUnauthorized()
        ->assertJsonPath('message', 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.');
});
