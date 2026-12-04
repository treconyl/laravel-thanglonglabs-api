<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function emailCaseUser(string $email, string $role): User
{
    return User::forceCreate([
        'name' => 'Case', 'username' => 'case-'.$role, 'email' => $email, 'password' => bcrypt('secret-pass'),
        'status' => User::ACTIVE, 'is_staff' => $role, 'email_verified_at' => now(),
    ]);
}

it('stores emails trimmed and lowercase', function () {
    expect(emailCaseUser('  Mixed.Case@Example.COM ', User::IS_USER)->fresh()->email)->toBe('mixed.case@example.com');
});

it('logs a customer in with the email typed in another case', function () {
    emailCaseUser('Customer@Example.com', User::IS_USER);

    $this->postJson('/api/v1/user/login', ['login' => 'CUSTOMER@example.com', 'password' => 'secret-pass'])
        ->assertOk()->assertJsonPath('status', true);
});

it('logs staff into the admin app with the email typed in another case', function () {
    emailCaseUser('Staff@Example.com', User::IS_STAFF);

    $this->postJson('/api/v1/admin/login', ['email' => 'STAFF@Example.com', 'password' => 'secret-pass'])
        ->assertOk()->assertJsonPath('status', true);
});
