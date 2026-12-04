<?php

/**
 * `customer_conventions.folder_naming_profile` replaces admin's hard-coded customer ids for
 * special folder parsing. Operators set it per customer; nothing is backfilled.
 */

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function fnpUser(string $suffix, string $isStaff, ?int $parentId = null): User
{
    return User::query()->create([
        'name' => 'Fnp '.$suffix,
        'username' => 'fnp-'.$suffix,
        'email' => 'fnp-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0943000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'parent_user_id' => $parentId,
        'email_verified_at' => now(),
    ]);
}

beforeEach(function () {
    $staff = fnpUser('staff', User::IS_STAFF);
    $role = Role::query()->create(['name' => 'Fnp role', 'description' => 'test']);
    foreach (['view-customer', 'update-customer'] as $key) {
        $role->permissions()->attach(Permission::query()->firstOrCreate(['key' => $key], ['name' => $key])->id);
    }
    $staff->roles()->attach($role->id);
    Sanctum::actingAs($staff);

    $this->customer = fnpUser('customer', User::IS_USER);
    $this->url = "/api/v1/admin/customer/{$this->customer->id}/conventions";
});

it('defaults to null, stores a valid profile and returns it on GET', function () {
    $this->getJson($this->url)->assertOk()->assertJsonPath('result.folder_naming_profile', null);

    $this->putJson($this->url, ['folder_naming_profile' => 't_frame_sets'])
        ->assertOk()->assertJsonPath('result.folder_naming_profile', 't_frame_sets');

    $this->getJson($this->url)->assertJsonPath('result.folder_naming_profile', 't_frame_sets');
});

it('rejects an unknown profile with 422', function () {
    $this->putJson($this->url, ['folder_naming_profile' => 'customer_304'])
        ->assertStatus(422)->assertJsonValidationErrors('folder_naming_profile');
});

it('keeps the stored profile when the key is omitted and clears it on explicit null', function () {
    $this->putJson($this->url, ['folder_naming_profile' => 'enlargement_60x90'])->assertOk();

    $this->putJson($this->url, ['recognition_mode' => 'file_only'])
        ->assertOk()->assertJsonPath('result.folder_naming_profile', 'enlargement_60x90');

    $this->putJson($this->url, ['folder_naming_profile' => null])
        ->assertOk()->assertJsonPath('result.folder_naming_profile', null);
});

it('lets a subaccount inherit the owner profile on GET', function () {
    $this->putJson($this->url, ['folder_naming_profile' => 't_frame_sets'])->assertOk();
    $sub = fnpUser('sub', User::IS_USER, $this->customer->id);

    $this->getJson("/api/v1/admin/customer/{$sub->id}/conventions")
        ->assertOk()->assertJsonPath('result.folder_naming_profile', 't_frame_sets');
});

it('returns the profile in /v1/user/me, a subaccount getting the owner one', function () {
    $this->putJson($this->url, ['folder_naming_profile' => 't_frame_sets'])->assertOk();
    $sub = fnpUser('sub-me', User::IS_USER, $this->customer->id);

    foreach ([$this->customer->fresh(), $sub] as $account) {
        Sanctum::actingAs($account);
        $this->getJson('/api/v1/user/me')->assertOk()
            ->assertJsonPath('result.convention.folder_naming_profile', 't_frame_sets');
    }
});
