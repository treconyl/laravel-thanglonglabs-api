<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.accountant_sync.enabled' => false]);

    Sanctum::actingAs(User::forceCreate([
        'name' => 'Admin',
        'username' => 'admin-ghost',
        'email' => 'admin-ghost@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
    ]));
});

it('hồ sơ khách không còn khoá zalo', function () {
    $customer = User::forceCreate([
        'name' => 'Khách thật',
        'username' => 'real-1',
        'email' => 'real@example.com',
        'password' => bcrypt('x'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
    ]);

    $result = $this->getJson('/api/v1/admin/customer/'.$customer->id)
        ->assertOk()->json('result');

    expect($result)->not->toHaveKeys(['zalo', 'zalo_accounts']);
});
