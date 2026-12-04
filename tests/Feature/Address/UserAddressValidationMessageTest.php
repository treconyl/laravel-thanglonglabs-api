<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function actingAsAddressOwner(): User
{
    $user = User::query()->create([
        'name' => 'Address User',
        'username' => 'address-msg-'.fake()->unique()->numerify('###'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0900000###'),
        'password' => 'password',
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
    Sanctum::actingAs($user);

    return $user;
}

function validAddressPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Nguyen Van An',
        'phone' => '0905123456',
        'address_type' => 'home',
        'address_line' => '123 Le Duan, P. Thach Thang, Q. Hai Chau',
        'province' => 'Da Nang',
        'postal_code' => '43000',
        'is_default' => false,
    ], $overrides);
}

it('never leaks a raw translation key when an address field is too long', function () {
    actingAsAddressOwner();

    $response = $this->postJson('/api/v1/user/addresses', validAddressPayload([
        'address_line' => str_repeat('a', 256),
    ]));

    $response->assertStatus(422);

    $message = $response->json('errors.address_line.0');

    expect($message)->not->toContain('validation.')
        ->and($message)->toContain('255 ký tự');
});

it('explains each address rule in Vietnamese with an example', function (string $field, array $payload, string $expected) {
    actingAsAddressOwner();

    $this->postJson('/api/v1/user/addresses', validAddressPayload($payload))
        ->assertStatus(422)
        ->assertJsonPath("errors.{$field}.0", $expected);
})->with([
    'name bỏ trống' => ['name', ['name' => ''], 'Vui lòng nhập tên người nhận, ví dụ: Nguyễn Văn An.'],
    'phone bỏ trống' => ['phone', ['phone' => ''], 'Vui lòng nhập số điện thoại, ví dụ: 0905123456.'],
    'phone sai định dạng' => ['phone', ['phone' => '090-abc'], 'Số điện thoại chỉ gồm chữ số (6-20 số), có thể bắt đầu bằng dấu +. Ví dụ: 0905123456 hoặc +84905123456.'],
    'address_line bỏ trống' => ['address_line', ['address_line' => ''], 'Vui lòng nhập địa chỉ chi tiết, ví dụ: 123 Lê Duẩn, P. Thạch Thang, Q. Hải Châu.'],
    'address_type sai' => ['address_type', ['address_type' => 'villa'], 'Loại địa chỉ chỉ được là: nhà riêng (home), công ty (company) hoặc khác (other).'],
    'postal_code sai' => ['postal_code', ['postal_code' => '43'], 'Mã bưu chính gồm 5-6 chữ số, ví dụ: 43000.'],
    'postal_code có chữ' => ['postal_code', ['postal_code' => 'ABC12'], 'Mã bưu chính gồm 5-6 chữ số, ví dụ: 43000.'],
]);

it('accepts a 5 or 6 digit postal code', function (string $postalCode) {
    actingAsAddressOwner();

    $this->postJson('/api/v1/user/addresses', validAddressPayload(['postal_code' => $postalCode]))
        ->assertOk()
        ->assertJsonPath('result.postal_code', $postalCode);
})->with(['43000', '550000']);

it('applies the same messages when updating an address', function () {
    actingAsAddressOwner();

    $created = $this->postJson('/api/v1/user/addresses', validAddressPayload())->assertOk();

    $this->putJson('/api/v1/user/addresses/'.$created->json('result.id'), validAddressPayload([
        'postal_code' => '1',
    ]))
        ->assertStatus(422)
        ->assertJsonPath('errors.postal_code.0', 'Mã bưu chính gồm 5-6 chữ số, ví dụ: 43000.');
});

it('falls back to the Vietnamese default message for rules without a custom message', function () {
    expect(trans('validation.max.string', ['attribute' => 'Địa chỉ chi tiết', 'max' => 255]))
        ->toBe('Địa chỉ chi tiết không được dài quá 255 ký tự.')
        ->and(trans('validation.attributes.postal_code'))->toBe('Mã bưu chính');
});
