<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('answers 404, not a Postgres cast error, for a non-numeric id', function (string $url) {
    Sanctum::actingAs(User::forceCreate([
        'name' => 'Route admin', 'username' => 'route-admin', 'email' => 'route-admin@example.com',
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF,
    ]));

    $this->getJson($url)->assertNotFound();
})->with([
    'admin order' => '/api/v1/admin/orders/abc',
    'admin customer' => '/api/v1/admin/customer/abc',
    'public product' => '/api/products/abc',
]);
