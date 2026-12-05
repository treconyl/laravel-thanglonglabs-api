<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** CSRF via a link: a GET (or a query string) must never run a control-center command. */
function controlCenterSuperAdmin(): User
{
    $user = User::forceCreate([
        'name' => 'Owner', 'username' => 'cc-owner', 'email' => 'cc-owner@example.com', 'password' => bcrypt('old-password'),
        'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF,
    ]);
    $user->roles()->sync([Role::query()->create(['name' => User::ROLE_SUPER_ADMIN, 'description' => 'sa'])->id]);

    return $user;
}

function controlCenterCommand(User $user): array
{
    return ['mode' => 'execute', 'domain' => 'admin_user', 'staff' => [['id' => $user->id, 'new_password' => 'hijacked-1']]];
}

it('only reads the radar on GET, whatever mode the query string names', function () {
    $owner = controlCenterSuperAdmin();
    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/admin/mobile-ops/control-center?'.http_build_query(controlCenterCommand($owner)))->assertOk();

    expect(Hash::check('old-password', $owner->fresh()->password))->toBeTrue();
});

it('ignores a command carried in the query string of a POST', function () {
    $owner = controlCenterSuperAdmin();
    Sanctum::actingAs($owner);

    $this->postJson('/api/v1/admin/mobile-ops/control-center?'.http_build_query(controlCenterCommand($owner)), []);

    expect(Hash::check('old-password', $owner->fresh()->password))->toBeTrue();
});

it('still runs a command sent in the POST body', function () {
    $owner = controlCenterSuperAdmin();
    Sanctum::actingAs($owner);

    $this->postJson('/api/v1/admin/mobile-ops/control-center', controlCenterCommand($owner))->assertOk();

    expect(Hash::check('hijacked-1', $owner->fresh()->password))->toBeTrue();
});
