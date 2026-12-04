<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const AUTH_SECRET_KEYS = [
    'password', 'remember_token', 'email_verification_code', 'email_verification_expires_at',
    'email_verification_attempts', 'two_factor_secret', 'two_factor_recovery_codes',
];

function authSecretUser(string $role): User
{
    return User::forceCreate([
        'name' => 'Secret '.$role, 'username' => 'secret-'.$role, 'email' => "secret-{$role}@example.com",
        'password' => bcrypt('secret-pass'), 'remember_token' => 'remember-me-token', 'status' => User::ACTIVE,
        'is_staff' => $role, 'email_verified_at' => now(),
        'email_verification_code' => '123456', 'email_verification_expires_at' => now()->addHour(), 'email_verification_attempts' => 1,
    ]);
}

it('keeps secrets out of the customer login response', function () {
    authSecretUser(User::IS_USER);

    $result = $this->postJson('/api/v1/user/login', ['login' => 'secret-user@example.com', 'password' => 'secret-pass'])
        ->assertOk()->assertJsonPath('status', true)->json('result');

    expect($result)->toHaveKeys(['id', 'email', 'token', 'wallet'])->not->toHaveKeys(AUTH_SECRET_KEYS)
        ->and(json_encode($result))->not->toContain('123456');
});

it('keeps secrets out of the admin login response', function () {
    authSecretUser(User::IS_STAFF);

    $result = $this->postJson('/api/v1/admin/login', ['email' => 'secret-staff@example.com', 'password' => 'secret-pass'])
        ->assertOk()->assertJsonPath('status', true)->json('result');

    expect($result)->toHaveKeys(['id', 'email', 'token', 'permissions'])->not->toHaveKeys(AUTH_SECRET_KEYS)
        ->and(json_encode($result))->not->toContain('123456');
});

it('keeps secrets out of the me endpoints and any plain user serialization', function (string $role, string $url) {
    Sanctum::actingAs($user = authSecretUser($role));

    $result = $this->getJson($url)->assertOk()->json('result');

    expect($result)->not->toHaveKeys(AUTH_SECRET_KEYS)
        ->and($user->fresh()->toArray())->not->toHaveKeys(AUTH_SECRET_KEYS);
})->with([
    'customer' => [User::IS_USER, '/api/v1/user/me'],
    'staff' => [User::IS_STAFF, '/api/v1/admin/me'],
]);
