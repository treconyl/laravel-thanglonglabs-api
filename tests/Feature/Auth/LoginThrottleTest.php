<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function throttleUser(string $isStaff, string $name = 'throttle'): User
{
    return User::query()->create([
        'name' => 'Throttle User',
        'username' => $name,
        'email' => $name.'@example.com',
        'phone' => fake()->unique()->numerify('0919######'),
        'password' => 'password123',
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'email_verified_at' => now(),
    ]);
}

dataset('login doors', [
    'customer' => ['/api/v1/user/login', 'login', User::IS_USER],
    'admin' => ['/api/v1/admin/login', 'email', User::IS_STAFF],
]);

it('answers 429 with the seconds left after 5 wrong passwords, per login and IP', function (string $url, string $field, string $isStaff) {
    $this->freezeTime();
    throttleUser($isStaff);
    throttleUser($isStaff, 'other');
    $try = fn (string $password, string $login = 'throttle@example.com') => $this->postJson($url, [$field => $login, 'password' => $password]);

    foreach (range(1, 5) as $ignored) {
        expect($try('wrong-password')->status())->not->toBe(429);
    }
    $this->travel(20)->seconds();

    // Blocked even with the right password, whatever the letter case of the email.
    $try('password123', 'THROTTLE@example.com')
        ->assertStatus(429)
        ->assertJsonPath('status', false)
        ->assertJsonPath('code', 'rate_limited')
        ->assertJsonPath('result.retry_after', 40);

    $try('password123', 'other@example.com')->assertOk()->assertJsonPath('status', true);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9']);
    $try('password123')->assertOk()->assertJsonPath('status', true);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

    $this->travel(41)->seconds();
    $try('password123')->assertOk()->assertJsonPath('status', true);
})->with('login doors');

it('forgets earlier failures after a correct password', function (string $url, string $field, string $isStaff) {
    throttleUser($isStaff);
    $try = fn (string $password) => $this->postJson($url, [$field => 'throttle@example.com', 'password' => $password]);

    foreach (range(1, 2) as $round) {
        foreach (range(1, 4) as $ignored) {
            $try('wrong-password');
        }
        $try('password123')->assertOk()->assertJsonPath('status', true);
    }
})->with('login doors');
