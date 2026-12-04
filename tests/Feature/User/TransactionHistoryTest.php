<?php

use App\Models\User;
use App\Models\Wallet\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function historyUser(?User $parent = null): User
{
    return User::query()->create([
        'parent_user_id' => $parent?->id,
        'name' => 'History User',
        'username' => 'history-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0916######'),
        'password' => 'password123',
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function historyRow(User $user, string $reference, int $amount = 100000): Transaction
{
    return Transaction::query()->create([
        'user_id' => $user->id, 'type' => 'deposit', 'status' => 'completed', 'amount' => $amount,
        'reference' => $reference, 'note' => 'Nạp tiền', 'provider' => 'bank', 'metadata' => ['bank' => 'x'],
    ]);
}

it('lists only the owner rows, newest first, paginated, without internal fields', function () {
    $owner = historyUser();
    historyRow($owner, 'OLD');
    $this->travel(1)->minutes();
    $newest = historyRow($owner, 'NEW', 250000);
    historyRow(historyUser($owner), 'TEAM');
    historyRow(historyUser(), 'FOREIGN');
    Sanctum::actingAs($owner);

    $first = $this->getJson('/api/v1/user/transaction-history?per_page=1')->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.last_page', 2);

    expect($first->json('data'))->toBe([[
        'id' => $newest->id,
        'reference' => 'NEW',
        'type' => 'deposit',
        'amount' => 250000,
        'currency' => 'VND',
        'status' => 'completed',
        'note' => 'Nạp tiền',
        'created_at' => $newest->created_at->format('Y-m-d H:i:s'),
    ]]);

    $this->getJson('/api/v1/user/transaction-history?per_page=1&page=2')->assertJsonPath('data.0.reference', 'OLD');
});

it('refuses a staff sub-account', function () {
    $owner = historyUser();
    historyRow($owner, 'OWNER');
    Sanctum::actingAs(historyUser($owner));

    $this->getJson('/api/v1/user/transaction-history')->assertForbidden()
        ->assertJsonPath('status', false)
        ->assertJsonMissingPath('data');
});

it('requires authentication', function () {
    $this->getJson('/api/v1/user/transaction-history')->assertUnauthorized();
});
