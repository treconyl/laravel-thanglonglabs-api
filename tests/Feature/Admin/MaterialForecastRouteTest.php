<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// The old route called MaterialService::getDemandForecast(), which never existed, so it only ever
// answered "Lỗi: Call to undefined method". Dead endpoint removed instead of shipping a fake forecast.
it('không còn route dự báo vật tư gọi vào phương thức không tồn tại', function () {
    $admin = User::query()->create([
        'name' => 'Admin',
        'username' => 'mf-admin',
        'email' => 'mf-admin@example.test',
        'phone' => '0900000002',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);
    $role = Role::query()->firstOrCreate(['name' => User::ROLE_ADMIN], ['description' => 'admin']);
    $admin->roles()->attach($role->id);

    Sanctum::actingAs($admin->fresh());

    $this->getJson('/api/v1/admin/materials/overview')->assertOk();
    $this->getJson('/api/v1/admin/materials/forecast')->assertNotFound();
});
