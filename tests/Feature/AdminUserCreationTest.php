<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// Tên hàm đặt riêng để không đụng helper ở các file test khác.
function adminTestStaff(): User
{
    return grantPermissions(User::query()->create([
        'name' => 'Admin Actor',
        'username' => 'actor-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('09########'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]), 'create-user');
}

it('tạo tài khoản nội bộ (staff/shipper) KHÔNG cần shop_name', function () {
    Sanctum::actingAs(adminTestStaff());
    Role::query()->create(['name' => 'shipper', 'description' => 'Giao hàng / Shipper']);

    $this->postJson('/api/v1/admin/admin', [
        'username' => 'shipper01',
        'name' => 'Shipper 01',
        'email' => 'shipper01@example.com',
        'phone' => '0900000111',
        'role' => 'shipper',
        'status' => 'active',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertOk()->assertJsonPath('status', true);

    $user = User::where('email', 'shipper01@example.com')->first();
    expect($user)->not->toBeNull();
    expect($user->is_staff)->toBe(User::IS_STAFF);
    expect($user->roles()->pluck('name')->all())->toContain('shipper');
});

it('báo lỗi khi tạo tài khoản nội bộ với vai trò không tồn tại', function () {
    Sanctum::actingAs(adminTestStaff());

    $this->postJson('/api/v1/admin/admin', [
        'username' => 'ghost01',
        'name' => 'Ghost',
        'email' => 'ghost01@example.com',
        'role' => 'khong-ton-tai',
        'status' => 'active',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertStatus(422)->assertJsonValidationErrors(['role']);
});

it('tạo khách hàng VẪN bắt buộc shop_name', function () {
    Sanctum::actingAs(adminTestStaff());

    $this->postJson('/api/v1/admin/customer', [
        'name' => 'Khách Không Shop',
        'email' => 'noshop@example.com',
        'role' => 'customer',
        'status' => 'active',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertStatus(422)->assertJsonValidationErrors(['shop_name']);
});
