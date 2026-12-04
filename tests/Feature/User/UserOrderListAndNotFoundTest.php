<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function listUser(?User $parent = null, string $isStaff = User::IS_USER): User
{
    return User::query()->create([
        'parent_user_id' => $parent?->id,
        'name' => 'List User',
        'username' => 'list-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0917######'),
        'password' => 'password123',
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'email_verified_at' => now(),
    ]);
}

function listOrder(User $user, string $code, array $overrides = []): Order
{
    return Order::query()->forceCreate([
        'code' => $code,
        'user_id' => $user->id,
        'status' => Order::STATUS_CREATED,
        'total_amount' => 100000,
        ...$overrides,
    ]);
}

it('keeps paused and cancelled first by default, and lists plain newest first with sort=newest', function () {
    $user = listUser();
    Sanctum::actingAs($user);
    listOrder($user, 'CANCELLED', ['status' => Order::STATUS_CANCELLED]);
    listOrder($user, 'PAUSED', ['cancel_reason' => '[TẠM DỪNG SỬA ĐƠN]']);
    listOrder($user, 'NEWEST');

    expect($this->getJson('/api/v1/user/orders')->assertOk()->json('data.*.code'))
        ->toBe(['PAUSED', 'CANCELLED', 'NEWEST']);
    expect($this->getJson('/api/v1/user/orders?sort=newest')->assertOk()->json('data.*.code'))
        ->toBe(['NEWEST', 'PAUSED', 'CANCELLED']);
});

it('answers 404 for a missing or foreign order on every id-bound customer route', function (string $method, string $path, array $payload) {
    $foreign = listOrder(listUser(), 'FOREIGN');
    Sanctum::actingAs(listUser());

    foreach ([[$foreign->id, $foreign->code], [999999, 'NOPE']] as [$id, $code]) {
        $this->json($method, '/api/v1/user/orders/'.str_replace(['{id}', '{code}'], [$id, $code], $path), $payload)
            ->assertNotFound()
            ->assertJsonPath('status', false);
    }

    expect($foreign->fresh()->status)->toBe(Order::STATUS_CREATED);
})->with([
    'show' => ['GET', '{id}', []],
    'invoice' => ['GET', '{id}/invoice', []],
    'qr' => ['GET', '{code}/qr', []],
    'print' => ['POST', '{id}/print', []],
    'scan items' => ['GET', '{id}/scan-items', []],
    'cancel' => ['POST', '{id}/cancel', ['cancel_reason' => 'Đổi ý']],
    'confirm now' => ['POST', '{id}/confirm', []],
    'check progress' => ['POST', '{id}/check-progress', []],
    'confirm cancel' => ['POST', '{id}/confirm-cancel', []],
    'stop meka' => ['POST', '{id}/stop-meka-only', []],
    'pause for edit' => ['POST', '{id}/pause-for-edit', []],
    'resume after edit' => ['POST', '{id}/resume-after-edit', []],
    'reprint photo' => ['POST', '{id}/reprint-photo', ['source_item_id' => 1, 'photo_index' => 0, 'product_id' => 1, 'quantity' => 1]],
]);

it('still lets the owner, a team member and lab staff read the order', function () {
    $owner = listUser();
    $member = listUser($owner);
    $order = listOrder($member, 'TEAMORDER');

    foreach ([$owner, $member, listUser(isStaff: User::IS_STAFF)] as $reader) {
        Sanctum::actingAs($reader->fresh());
        $this->getJson("/api/v1/user/orders/{$order->id}")->assertOk()->assertJsonPath('result.code', 'TEAMORDER');
        $this->postJson("/api/v1/user/orders/{$order->id}/print")->assertOk()->assertJsonPath('status', true);
    }
});
