<?php

use App\Models\Address;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createAddressUser(): User
{
    return User::query()->create([
        'name' => 'Address User',
        'username' => 'address-user-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0900000###'),
        'password' => 'password',
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

it('stores an address with type and default flag', function () {
    $user = createAddressUser();
    Sanctum::actingAs($user);

    $response = $this->postJson('/api/v1/user/addresses', [
        'name' => 'Nguyen Van A',
        'phone' => '0901234567',
        'address_type' => 'home',
        'address_line' => '123 Le Loi',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700000',
        'is_default' => true,
    ]);

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.address_type', 'home')
        ->assertJsonPath('result.is_default', true);

    $this->assertDatabaseHas('addresses', [
        'user_id' => $user->id,
        'address_type' => 'home',
        'is_default' => true,
    ]);
});

it('keeps only one default address when creating a new default address', function () {
    $user = createAddressUser();
    Sanctum::actingAs($user);

    $firstAddress = Address::query()->create([
        'user_id' => $user->id,
        'name' => 'First Address',
        'phone' => '0901234567',
        'address_type' => 'home',
        'address_line' => '123 Le Loi',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700000',
        'is_default' => true,
    ]);

    $this->postJson('/api/v1/user/addresses', [
        'name' => 'Second Address',
        'phone' => '0901234568',
        'address_type' => 'company',
        'address_line' => '456 Nguyen Hue',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700001',
        'is_default' => true,
    ])->assertOk()->assertJsonPath('result.is_default', true);

    expect($firstAddress->fresh()->is_default)->toBeFalse();
    expect(Address::query()->where('user_id', $user->id)->where('is_default', true)->count())->toBe(1);
});

it('updates address type and default status', function () {
    $user = createAddressUser();
    Sanctum::actingAs($user);

    $defaultAddress = Address::query()->create([
        'user_id' => $user->id,
        'name' => 'Default Address',
        'phone' => '0901234567',
        'address_type' => 'home',
        'address_line' => '123 Le Loi',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700000',
        'is_default' => true,
    ]);

    $secondaryAddress = Address::query()->create([
        'user_id' => $user->id,
        'name' => 'Secondary Address',
        'phone' => '0901234568',
        'address_type' => 'other',
        'address_line' => '456 Nguyen Hue',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700001',
        'is_default' => false,
    ]);

    $response = $this->putJson("/api/v1/user/addresses/{$secondaryAddress->id}", [
        'name' => 'Company Address',
        'phone' => '0901234568',
        'address_type' => 'company',
        'address_line' => '456 Nguyen Hue',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700001',
        'is_default' => true,
    ]);

    $response->assertOk()
        ->assertJsonPath('result.address_type', 'company')
        ->assertJsonPath('result.is_default', true);

    expect($secondaryAddress->fresh()->is_default)->toBeTrue();
    expect($defaultAddress->fresh()->is_default)->toBeFalse();
});

it('lists default addresses first and then recently updated addresses', function () {
    $user = createAddressUser();
    Sanctum::actingAs($user);

    $olderAddress = Address::query()->create([
        'user_id' => $user->id,
        'name' => 'Older Address',
        'phone' => '0901234567',
        'address_type' => 'other',
        'address_line' => '123 Le Loi',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700000',
        'is_default' => false,
    ]);
    $olderAddress->forceFill([
        'created_at' => now()->subDay(),
        'updated_at' => now()->subDay(),
    ])->saveQuietly();

    $defaultAddress = Address::query()->create([
        'user_id' => $user->id,
        'name' => 'Default Address',
        'phone' => '0901234568',
        'address_type' => 'home',
        'address_line' => '456 Nguyen Hue',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700001',
        'is_default' => true,
    ]);
    $defaultAddress->forceFill([
        'created_at' => now()->subDays(2),
        'updated_at' => now()->subDays(2),
    ])->saveQuietly();

    $latestAddress = Address::query()->create([
        'user_id' => $user->id,
        'name' => 'Latest Address',
        'phone' => '0901234569',
        'address_type' => 'company',
        'address_line' => '789 Tran Hung Dao',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700002',
        'is_default' => false,
    ]);
    $latestAddress->forceFill([
        'created_at' => now(),
        'updated_at' => now(),
    ])->saveQuietly();

    $response = $this->getJson('/api/v1/user/addresses');

    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.0.id', $defaultAddress->id)
        ->assertJsonPath('result.1.id', $latestAddress->id)
        ->assertJsonPath('result.2.id', $olderAddress->id);
});

it('deletes a default address successfully', function () {
    $user = createAddressUser();
    Sanctum::actingAs($user);

    $address = Address::query()->create([
        'user_id' => $user->id,
        'name' => 'Default Address',
        'phone' => '0901234567',
        'address_type' => 'home',
        'address_line' => '123 Le Loi',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700000',
        'is_default' => true,
    ]);

    $this->deleteJson("/api/v1/user/addresses/{$address->id}")
        ->assertOk()
        ->assertJsonPath('status', true);

    $this->assertSoftDeleted('addresses', [
        'id' => $address->id,
    ]);
});
