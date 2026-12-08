<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** @param array<string, mixed> $attributes */
function autoCodeUser(array $attributes = []): User
{
    return User::create($attributes + [
        'name' => 'Shop',
        'username' => 'u_'.Str::random(8),
        'email' => Str::random(8).'@example.com',
        'password' => 'password123',
        'status' => User::ACTIVE,
    ]);
}

it('gives every new owner customer KH-{id}, whatever path created it', function () {
    // `is_staff` left to the column default, as sign-up paths may do.
    $implicit = autoCodeUser();
    $explicit = autoCodeUser(['is_staff' => User::IS_USER, 'customer_code' => '']);

    expect($implicit->customer_code)->toBe('KH-'.$implicit->id)
        ->and($implicit->fresh()->customer_code)->toBe('KH-'.$implicit->id)
        ->and($explicit->fresh()->customer_code)->toBe('KH-'.$explicit->id);
});

it('keeps a code that was chosen, and leaves staff and sub-accounts without one', function () {
    $chosen = autoCodeUser(['customer_code' => '24042']);
    $member = autoCodeUser(['parent_user_id' => $chosen->id]);
    $staff = autoCodeUser(['is_staff' => User::IS_STAFF]);

    expect($chosen->fresh()->customer_code)->toBe('24042')
        ->and($member->fresh()->customer_code)->toBeNull()
        ->and($staff->fresh()->customer_code)->toBeNull();
});

it('never overwrites a real code when saving a partially selected model', function () {
    $owner = autoCodeUser(['customer_code' => '24042']);

    User::query()->select('id', 'name')->find($owner->id)->update(['name' => 'Renamed']);

    expect($owner->fresh()->customer_code)->toBe('24042');
});

it('does not share a KH-{id} another account already holds', function () {
    $first = autoCodeUser();
    $first->update(['customer_code' => 'KH-'.($first->id + 1)]);

    $second = autoCodeUser();

    expect($second->customer_code)->toBe('KH-'.$second->id.'-2');
});

it('backfills blank owners only with --apply', function () {
    $owner = withoutCustomerCode(autoCodeUser());
    $member = autoCodeUser(['parent_user_id' => $owner->id]);

    $this->artisan('customer:backfill-codes')->assertSuccessful();
    expect($owner->fresh()->customer_code)->toBeNull();

    $this->artisan('customer:backfill-codes', ['--apply' => true])->assertSuccessful();
    expect($owner->fresh()->customer_code)->toBe('KH-'.$owner->id)
        ->and($member->fresh()->customer_code)->toBeNull();
});

it('writes nothing and reports when a backfilled code would clash', function () {
    $blank = withoutCustomerCode(autoCodeUser());
    $other = withoutCustomerCode(autoCodeUser());
    DB::table('users')->insert([
        'name' => 'Holder', 'username' => 'holder', 'email' => 'holder@example.com', 'password' => 'x',
        'is_staff' => User::IS_USER, 'customer_code' => 'KH-'.$blank->id,
    ]);

    $this->artisan('customer:backfill-codes', ['--apply' => true])
        ->expectsOutputToContain('mã KH-'.$blank->id.' đang thuộc khách')
        ->assertFailed();

    expect($blank->fresh()->customer_code)->toBeNull()
        ->and($other->fresh()->customer_code)->toBeNull();
});

it('shows "not linked" on the debt statement while the accountant has no partner for the code yet', function () {
    config(['brand.accountant_url' => 'https://ketoan.test']);
    Http::fake(['ketoan.test/*' => Http::response(['status' => false], 404)]);
    Sanctum::actingAs(autoCodeUser(['is_staff' => User::IS_USER])->refresh());

    $this->getJson('/api/v1/user/debt-statement')->assertOk()->assertJsonPath('result.has_accountant_link', false);
});
