<?php

use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('rejects assigning a shipper that does not exist with a Vietnamese 422 instead of a SQL error', function () {
    $admin = User::forceCreate([
        'name' => 'Ship admin', 'username' => 'ship-admin', 'email' => 'ship-admin@example.com',
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF,
    ]);
    $admin->roles()->sync([Role::query()->firstOrCreate(['name' => User::ROLE_SUPER_ADMIN], ['description' => 'sa'])->id]);
    $order = Order::forceCreate(['user_id' => $admin->id, 'code' => 'ODSHIP1', 'status' => Order::STATUS_DELIVERING, 'total_amount' => 0]);
    Sanctum::actingAs($admin);

    $this->postJson("/api/v1/admin/orders/{$order->id}/assign-shipper", ['delivery_user_id' => 999999])
        ->assertUnprocessable()
        ->assertJsonPath('errors.delivery_user_id.0', 'Không tìm thấy người giao hàng.');

    expect($order->refresh()->delivery_user_id)->toBeNull();
});
