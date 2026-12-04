<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('exposes the full status list and undelivered helper list', function () {
    expect(Order::statusList())->toBe([
        Order::STATUS_CREATED,
        Order::STATUS_PRINTING,
        Order::STATUS_PRINTED,
        Order::STATUS_IN_PRODUCTION,
        Order::STATUS_PRODUCED,
        Order::STATUS_DELIVERING,
        Order::STATUS_DELIVERED,
        Order::STATUS_CANCELLED,
    ])->and(Order::undeliveredStatusList())->toBe([
        Order::STATUS_CREATED,
        Order::STATUS_PRINTING,
        Order::STATUS_PRINTED,
        Order::STATUS_IN_PRODUCTION,
        Order::STATUS_PRODUCED,
        Order::STATUS_DELIVERING,
        Order::STATUS_CANCELLED,
    ]);
});

it('exposes no shipping board or delivery actions on the customer api', function () {
    $customer = User::query()->create([
        'name' => 'Shipping User',
        'username' => 'shipping-user-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0912000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
    $someoneElse = Order::query()->create([
        'code' => 'OD'.fake()->unique()->numerify('######'),
        'user_id' => User::query()->create([
            'name' => 'Other Shop',
            'username' => 'other-shop-'.fake()->unique()->numerify('###'),
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('password123'),
        ])->id,
        'status' => Order::STATUS_PRODUCED,
        'payment_status' => 'paid',
        'total_amount' => 100000,
    ]);
    Sanctum::actingAs($customer);

    // API-10: these let any customer list every order and mark any order delivered.
    // No client called them (shippers work on /v1/admin), so they were removed.
    $this->getJson('/api/v1/user/orders/shipping')->assertNotFound();
    $this->postJson("/api/v1/user/orders/{$someoneElse->id}/shipping/start")->assertNotFound();
    $this->postJson("/api/v1/user/orders/{$someoneElse->id}/shipping/complete", [
        'proofs' => [['url' => '/storage/x.jpg', 'type' => 'image']],
    ])->assertNotFound();

    expect($someoneElse->fresh()->status)->toBe(Order::STATUS_PRODUCED);
});
