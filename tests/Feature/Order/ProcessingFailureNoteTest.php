<?php

use App\Jobs\ProcessOrderImages;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('keeps the raw AI failure detail out of the customer order detail (fail_reason and status-log note)', function () {
    $customer = User::query()->create([
        'name' => 'Khách PFN', 'username' => 'pfn-customer', 'email' => 'pfn@example.test', 'phone' => '0900000771',
        'password' => Hash::make('password123'), 'status' => User::ACTIVE, 'is_staff' => User::IS_USER, 'email_verified_at' => now(),
    ]);
    $order = Order::forceCreate(['code' => 'PFN000001', 'user_id' => $customer->id, 'status' => Order::STATUS_CREATED, 'total_amount' => 1000]);

    (new ProcessOrderImages($order->id))->failed(new RuntimeException('cURL error 7: Failed to connect to 10.9.8.7 port 8001'));

    expect($order->fresh()->fail_reason)->not->toContain('10.9.8.7');

    Sanctum::actingAs($customer);
    $body = $this->getJson("/api/v1/user/orders/{$order->id}")->assertOk()->getContent();

    expect($body)->not->toContain('10.9.8.7')
        ->and($body)->not->toContain('cURL');
});
