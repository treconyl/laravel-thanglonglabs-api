<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function pgCiUser(string $email, string $name = 'Nguyễn Văn A'): int
{
    return DB::table('users')->insertGetId([
        'name' => $name,
        'username' => 'ci-'.md5($email),
        'email' => $email,
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('matches code, name and email columns ignoring case and accents', function () {
    $id = pgCiUser('Mixed.Case@Example.com');

    expect(DB::table('users')->where('email', 'mixed.case@example.com')->value('id'))->toBe($id)
        ->and(DB::table('users')->where('name', 'nguyen van a')->value('id'))->toBe($id)
        ->and(DB::table('users')->where('name', 'like', '%NGUYEN%')->value('id'))->toBe($id);
});

it('refuses an email that differs only by case', function () {
    pgCiUser('dup@example.com');

    expect(fn () => pgCiUser('DUP@Example.com'))->toThrow(QueryException::class);
});

it('logs a customer in whatever case the email is typed in', function () {
    User::forceCreate([
        'name' => 'Login', 'username' => 'ci-login', 'email' => 'Login.User@Example.com',
        'password' => bcrypt('password'), 'status' => User::ACTIVE, 'is_staff' => User::IS_USER, 'email_verified_at' => now(),
    ]);

    expect(DB::table('users')->where('username', 'ci-login')->value('email'))->toBe('login.user@example.com');
    $this->postJson('/api/v1/user/login', ['login' => 'LOGIN.user@example.COM', 'password' => 'password'])
        ->assertOk()->assertJsonPath('status', true);
});

it('runs whereRegexpCi on a case-insensitive column', function () {
    $orderId = DB::table('orders')->insertGetId([
        'code' => 'ODRX1', 'user_id' => pgCiUser('rx@example.com'), 'status' => 'created', 'total_amount' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach (['AB12-3T', 'b20', 'T5x', 'Khung'] as $code) {
        DB::table('order_items')->insert(['order_id' => $orderId, 'product_code' => $code, 'product_name' => $code, 'created_at' => now(), 'updated_at' => now()]);
    }

    $codes = fn (string $re, bool $not = false): array => DB::table('order_items')
        ->whereRegexpCi('product_code', $re, $not)->orderBy('id')->pluck('product_code')->all();

    expect($codes('^(b|ab)[0-9]'))->toBe(['AB12-3T', 'b20'])
        ->and($codes('^(t[0-9]|bk)', true))->toBe(['AB12-3T', 'b20', 'Khung']);
});
