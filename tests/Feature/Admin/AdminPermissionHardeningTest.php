<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Wallet\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function hardeningUser(string $key, string $isStaff = User::IS_STAFF, ?string $role = null, array $keys = []): User
{
    $user = User::forceCreate([
        'name' => 'U '.$key, 'username' => 'hard-'.$key, 'email' => "hard-{$key}@example.com",
        'password' => bcrypt('old-password'), 'status' => User::ACTIVE, 'is_staff' => $isStaff, 'shop_name' => 'Shop '.$key,
    ]);

    if ($role !== null) {
        $roleModel = Role::query()->firstOrCreate(['name' => $role], ['description' => $role]);
        foreach ($keys as $permissionKey) {
            $roleModel->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['key' => $permissionKey], ['name' => $permissionKey])->id]);
        }
        $user->roles()->sync([$roleModel->id]);
    }

    return $user->fresh();
}

function adminPayload(array $overrides = []): array
{
    return array_merge(['name' => 'X', 'email' => 'x-'.uniqid().'@example.com', 'status' => 'active'], $overrides);
}

it('refuses a production staff promoting itself to super-admin', function () {
    Role::query()->create(['name' => User::ROLE_SUPER_ADMIN, 'description' => 'sa']);
    $staff = hardeningUser('prod', role: User::ROLE_PRODUCTION, keys: ['viewAny-order', 'view-order']);
    Sanctum::actingAs($staff);

    $this->putJson("/api/v1/admin/admin/{$staff->id}", adminPayload(['email' => $staff->email, 'role' => User::ROLE_SUPER_ADMIN]))
        ->assertForbidden();

    expect($staff->fresh()->isSuperAdmin())->toBeFalse();
});

it('refuses a user manager granting super-admin or touching a super-admin account', function () {
    $owner = hardeningUser('owner', role: User::ROLE_SUPER_ADMIN);
    $manager = hardeningUser('mgr', role: 'admin', keys: ['update-user', 'create-user', 'delete-user']);
    $other = hardeningUser('other', role: User::ROLE_PRODUCTION);
    Sanctum::actingAs($manager);

    $this->putJson("/api/v1/admin/admin/{$other->id}", adminPayload(['email' => $other->email, 'role' => User::ROLE_SUPER_ADMIN]))->assertForbidden();
    $this->putJson("/api/v1/admin/admin/{$owner->id}", adminPayload(['email' => $owner->email, 'password' => 'new-password', 'password_confirmation' => 'new-password']))->assertForbidden();
    $this->deleteJson("/api/v1/admin/admin/{$owner->id}")->assertForbidden();
    $this->postJson('/api/v1/admin/admin', adminPayload(['username' => 'evil', 'role' => User::ROLE_SUPER_ADMIN, 'password' => 'password123', 'password_confirmation' => 'password123']))->assertForbidden();

    expect(Hash::check('old-password', $owner->fresh()->password))->toBeTrue()
        ->and($other->fresh()->isSuperAdmin())->toBeFalse()
        ->and(User::where('username', 'evil')->exists())->toBeFalse();

    // The same manager still edits ordinary staff.
    $this->putJson("/api/v1/admin/admin/{$other->id}", adminPayload(['email' => $other->email, 'name' => 'Renamed']))->assertOk();
    expect($other->fresh()->name)->toBe('Renamed');
});

it('keeps super-admin full access even without any permission key', function () {
    $owner = hardeningUser('owner', role: User::ROLE_SUPER_ADMIN);
    $other = hardeningUser('other', role: User::ROLE_PRODUCTION);
    Sanctum::actingAs($owner);

    $this->putJson("/api/v1/admin/admin/{$other->id}", adminPayload(['email' => $other->email, 'role' => User::ROLE_SUPER_ADMIN]))->assertOk();
    expect($other->fresh()->isSuperAdmin())->toBeTrue();

    $this->getJson('/api/v1/admin/roles')->assertOk();
    $this->getJson('/api/v1/admin/settings')->assertOk();
});

it('locks staff screens behind their permission keys', function (string $method, string $uri) {
    $customer = hardeningUser('cust', User::IS_USER);
    $wallet = Wallet::where('user_id', $customer->id)->firstOrFail();
    Sanctum::actingAs(hardeningUser('prod', role: User::ROLE_PRODUCTION, keys: ['viewAny-order', 'view-order']));

    $uri = str_replace(['{customer}', '{wallet}'], [$customer->id, $wallet->id], $uri);
    $this->json($method, $uri, ['wallet_action' => 'topup', 'wallet_amount' => 1000000, 'name' => 'x', 'role' => User::ROLE_SUPER_ADMIN])
        ->assertForbidden();

    expect((float) $wallet->fresh()->balance)->toBe(0.0);
})->with([
    'admin list' => ['GET', '/api/v1/admin/admin'],
    'roles create' => ['POST', '/api/v1/admin/roles'],
    'roles list' => ['GET', '/api/v1/admin/roles'],
    'permissions create' => ['POST', '/api/v1/admin/permissions'],
    'wallet topup' => ['PUT', '/api/v1/admin/wallet/{wallet}'],
    'customer update' => ['PUT', '/api/v1/admin/customer/{customer}'],
    'settings list' => ['GET', '/api/v1/admin/settings'],
    'settings update' => ['PUT', '/api/v1/admin/settings/update-all'],
    'setting field create' => ['POST', '/api/v1/admin/settings/fields'],
]);

it('stops a role manager from editing or deleting the super-admin role', function () {
    $superRole = Role::query()->create(['name' => User::ROLE_SUPER_ADMIN, 'description' => 'sa']);
    $manager = hardeningUser('mgr', role: 'admin', keys: ['viewAny-user', 'update-user']);
    $ownRole = $manager->roles->first();
    Sanctum::actingAs($manager);

    $this->putJson("/api/v1/admin/roles/{$superRole->id}", ['name' => 'renamed'])->assertForbidden();
    $this->deleteJson("/api/v1/admin/roles/{$superRole->id}")->assertForbidden();
    $this->getJson("/api/v1/admin/roles?ids={$superRole->id}&action=delete")->assertForbidden();
    $this->putJson("/api/v1/admin/roles/{$ownRole->id}", ['name' => User::ROLE_SUPER_ADMIN])->assertStatus(422);

    expect(Role::where('name', User::ROLE_SUPER_ADMIN)->count())->toBe(1);
});

it('needs update-user to bulk delete roles through the list endpoint', function () {
    $victim = Role::query()->create(['name' => 'workshop', 'description' => 'w']);
    Sanctum::actingAs(hardeningUser('viewer', role: 'viewer', keys: ['viewAny-user']));

    $this->getJson("/api/v1/admin/roles?ids={$victim->id}&action=delete")->assertForbidden();
    expect(Role::query()->whereKey($victim->id)->exists())->toBeTrue();

    Sanctum::actingAs(hardeningUser('editor', role: 'editor', keys: ['viewAny-user', 'update-user']));
    $this->getJson("/api/v1/admin/roles?ids={$victim->id}&action=delete")->assertOk()->assertJsonPath('status', true);
    expect(Role::query()->whereKey($victim->id)->exists())->toBeFalse();
});

it('denies a bare admin.permission route that is not on the staff allowlist', function () {
    Route::middleware(['api', 'auth:sanctum', 'admin.permission'])->get('api/v1/admin/brand-new-module', fn () => 'ok');
    $owner = hardeningUser('owner', role: User::ROLE_SUPER_ADMIN);

    Sanctum::actingAs(hardeningUser('prod', role: User::ROLE_PRODUCTION));
    $this->getJson('/api/v1/admin/brand-new-module')->assertForbidden();
    $this->getJson('/api/v1/admin/me')->assertOk();

    Sanctum::actingAs($owner);
    $this->getJson('/api/v1/admin/brand-new-module')->assertOk();
});

it('refuses a customer editor giving a customer the super-admin role', function () {
    Role::query()->create(['name' => User::ROLE_SUPER_ADMIN, 'description' => 'sa']);
    $customer = hardeningUser('cust', User::IS_USER);
    Sanctum::actingAs(hardeningUser('sales', role: 'sales', keys: ['update-customer']));

    $this->putJson("/api/v1/admin/customer/{$customer->id}", ['name' => 'C', 'shop_name' => 'S', 'email' => $customer->email, 'status' => 'active', 'role' => User::ROLE_SUPER_ADMIN])
        ->assertForbidden();

    expect($customer->fresh()->isSuperAdmin())->toBeFalse();
});
