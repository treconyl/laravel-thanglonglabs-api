<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** A code change must move the accountant partner, or not be saved at all. */
beforeEach(function () {
    config([
        'services.accountant_sync.enabled' => true,
        'services.accountant_sync.endpoint' => 'https://ketoan.test/api/order-sync',
        'services.accountant_sync.partner_endpoint' => null,
        'services.accountant_sync.token' => 'secret',
    ]);

    Sanctum::actingAs(grantPermissions(User::forceCreate([
        'name' => 'Admin', 'username' => 'admin', 'email' => 'admin@example.com',
        'password' => 'password123', 'status' => User::ACTIVE, 'is_staff' => User::IS_STAFF,
    ]), 'update-customer'));

    $this->customer = User::forceCreate([
        'name' => 'Studio', 'shop_name' => 'Studio', 'username' => 'studio', 'email' => 'studio@example.com',
        'password' => 'password123', 'status' => User::ACTIVE, 'is_staff' => User::IS_USER,
    ]);
});

function renameCustomer(string $code, string $name = 'Studio')
{
    return test()->putJson('/api/v1/admin/customer/'.test()->customer->id, [
        'name' => $name, 'shop_name' => 'Studio', 'email' => 'studio@example.com',
        'status' => User::ACTIVE, 'customer_code' => $code,
    ])->assertOk();
}

/** @param array<string, mixed> $result */
function accountantAnswers(array $result): void
{
    Http::fake(['ketoan.test/*' => Http::response(['status' => true, 'message' => 'ok', 'result' => $result])]);
}

it('sends the old code so the accountant renames that partner, then saves', function () {
    accountantAnswers(['code_renames' => [['code' => '24042', 'previous_code' => 'KH-'.$this->customer->id]], 'errors' => []]);

    renameCustomer('24042')->assertJsonPath('status', true);

    expect($this->customer->fresh()->customer_code)->toBe('24042');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['customers'][0]['code'] === '24042'
        && $request['customers'][0]['previous_code'] === 'KH-'.$this->customer->id
        && $request['overwrite'] === false);
});

it('saves nothing when the accountant refuses', function () {
    accountantAnswers(['code_renames' => [], 'errors' => [['code' => '24042', 'message' => 'Mã "24042" đã thuộc đối tượng khác.']]]);

    $response = renameCustomer('24042', 'New name')->assertJsonPath('status', false);

    expect($response->json('message'))->toContain('Chưa lưu')->toContain('đã thuộc đối tượng khác')
        ->and($this->customer->fresh()->only(['customer_code', 'name']))
        ->toBe(['customer_code' => 'KH-'.$this->customer->id, 'name' => 'Studio']);
});

it('saves nothing when the accountant is unreachable or errors', function (Closure $fake) {
    Http::fake(['ketoan.test/*' => $fake]);

    renameCustomer('24042')->assertJsonPath('status', false);

    expect($this->customer->fresh()->customer_code)->toBe('KH-'.$this->customer->id);
})->with([
    'timeout' => [fn () => throw new ConnectionException('timed out')],
    'http 500' => [fn () => Http::response(['status' => false], 500)],
]);

it('repeats a rename whose answer was lost, then saves', function () {
    Http::fake(['ketoan.test/*' => Http::sequence()
        ->pushStatus(500)
        ->push(['status' => true, 'message' => 'ok', 'result' => ['code_renames' => [], 'errors' => []]])]);

    renameCustomer('24042')->assertJsonPath('status', true);

    expect($this->customer->fresh()->customer_code)->toBe('24042');
    Http::assertSentCount(2);
});

it('says the accountant may already have renamed when both attempts fail', function () {
    Http::fake(['ketoan.test/*' => Http::response([], 500)]);

    expect(renameCustomer('24042')->json('message'))->toContain('có thể ĐÃ đổi mã')->toContain('24042');
    Http::assertSentCount(2);
});

it('saves nothing when the accountant build does not know about renames', function () {
    accountantAnswers(['created' => ['24042']]);

    renameCustomer('24042')->assertJsonPath('status', false);

    expect($this->customer->fresh()->customer_code)->toBe('KH-'.$this->customer->id);
});

it('does not ask to rename a KH-{id} that is really another account code', function () {
    $implicit = 'KH-'.$this->customer->id;
    DB::table('users')->where('id', $this->customer->id)->update(['customer_code' => null]);
    User::forceCreate([
        'name' => 'Other', 'username' => 'other', 'email' => 'other@example.com', 'password' => 'password123',
        'is_staff' => User::IS_USER, 'customer_code' => $implicit,
    ]);
    accountantAnswers(['code_renames' => []]);

    renameCustomer('24042')->assertJsonPath('status', true);

    Http::assertSent(fn ($request) => ! array_key_exists('previous_code', $request['customers'][0]));
});

it('saves locally and says the accountant was not changed when sync is off', function () {
    config(['services.accountant_sync.enabled' => false]);
    Http::fake();

    $response = renameCustomer('24042')->assertJsonPath('status', true);

    expect($response->json('message'))->toContain('CHƯA đổi')
        ->and($this->customer->fresh()->customer_code)->toBe('24042');
    Http::assertNothingSent();
});
