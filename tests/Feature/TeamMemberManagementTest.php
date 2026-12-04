<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createOwnerUser(): User
{
    return User::query()->create([
        'name' => 'Owner User',
        'username' => 'owner-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0901000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function createTeamMember(User $owner): User
{
    return User::query()->create([
        'parent_user_id' => $owner->id,
        'name' => 'Staff User',
        'username' => 'staff-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0902000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

it('allows an owner to create a team member', function () {
    $owner = createOwnerUser();
    Sanctum::actingAs($owner);

    $response = $this->postJson('/api/v1/user/team-members', [
        'name' => 'Photo Staff',
        'username' => 'photo-staff',
        'email' => 'photo-staff@example.com',
        'phone' => '0903333444',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'status' => User::ACTIVE,
    ]);

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.parent_user_id', $owner->id)
        ->assertJsonPath('result.account_type', 'staff')
        ->assertJsonPath('result.can_view_finance', false);

    $this->assertDatabaseHas('users', [
        'email' => 'photo-staff@example.com',
        'parent_user_id' => $owner->id,
    ]);
});

it('allows an owner to list and update their team members', function () {
    $owner = createOwnerUser();
    $teamMember = createTeamMember($owner);
    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/user/team-members')
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.0.id', $teamMember->id);

    $this->putJson("/api/v1/user/team-members/{$teamMember->id}", [
        'name' => 'Updated Staff',
        'username' => $teamMember->username,
        'email' => $teamMember->email,
        'phone' => $teamMember->phone,
        'status' => User::INACTIVE,
    ])->assertOk()
        ->assertJsonPath('result.status', User::INACTIVE);

    expect($teamMember->fresh()->status)->toBe(User::INACTIVE);
});

it('allows an owner to reset their team member password and the team member can log in', function () {
    $owner = createOwnerUser();
    $teamMember = createTeamMember($owner);
    Sanctum::actingAs($owner);

    $this->postJson("/api/v1/user/team-members/{$teamMember->id}/reset-password", [
        'password' => 'new-password123',
        'password_confirmation' => 'new-password123',
    ])->assertOk()
        ->assertJsonPath('status', true);

    $this->postJson('/api/v1/user/login', [
        'login' => $teamMember->email,
        'password' => 'new-password123',
    ])->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.parent_user_id', $owner->id)
        ->assertJsonPath('result.account_type', 'staff')
        ->assertJsonPath('result.can_view_finance', false);
});

it('prevents staff subaccounts from managing team members', function () {
    $owner = createOwnerUser();
    $teamMember = createTeamMember($owner);
    Sanctum::actingAs($teamMember);

    $this->getJson('/api/v1/user/team-members')
        ->assertForbidden();

    $this->postJson('/api/v1/user/team-members', [
        'name' => 'Blocked Staff',
        'username' => 'blocked-staff',
        'email' => 'blocked-staff@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertForbidden();
});
