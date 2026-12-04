<?php

use App\Models\Role;
use App\Models\User;
use App\Models\Wallet\Transaction;
use App\Models\Wallet\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function walletUser(string $key, bool $staff = false): User
{
    $user = User::forceCreate([
        'name' => 'Wallet '.$key, 'username' => 'wallet-'.$key, 'email' => "wallet-{$key}@example.com",
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => $staff ? User::IS_STAFF : User::IS_USER,
    ]);
    if ($staff) {
        $user->roles()->sync([Role::query()->firstOrCreate(['name' => User::ROLE_SUPER_ADMIN], ['display_name' => 'sa', 'description' => 'sa'])->id]);
    }

    return $user;
}

it('does not collide on the transaction reference when two wallet ops land in the same second', function () {
    Sanctum::actingAs(walletUser('admin', true));
    $customer = walletUser('customer');
    $wallet = Wallet::where('user_id', $customer->id)->firstOrFail();

    // Earlier ops already took the references the old per-second default would generate.
    foreach (range(0, 5) as $offset) {
        Transaction::create(['user_id' => $customer->id, 'type' => 'deposit', 'status' => 'completed', 'amount' => 1, 'reference' => 'admin'.(time() + $offset)]);
    }

    $this->putJson("/api/v1/admin/wallet/{$wallet->id}", ['wallet_action' => 'topup', 'wallet_amount' => 50000, 'wallet_note' => 'Nạp tiền'])
        ->assertOk()->assertJsonPath('status', true)->assertJsonPath('result.balance_after', '50000.00');

    expect((float) $wallet->fresh()->balance)->toBe(50000.0)
        ->and(Transaction::where('user_id', $customer->id)->count())->toBe(7);
});

it('rejects a duplicate wallet_reference with a Vietnamese validation error and leaves the balance untouched', function () {
    Sanctum::actingAs(walletUser('admin', true));
    $customer = walletUser('customer');
    $wallet = Wallet::where('user_id', $customer->id)->firstOrFail();
    Transaction::create(['user_id' => $customer->id, 'type' => 'deposit', 'status' => 'completed', 'amount' => 1, 'reference' => 'bank-123']);

    $this->putJson("/api/v1/admin/wallet/{$wallet->id}", ['wallet_action' => 'topup', 'wallet_amount' => 1000, 'wallet_note' => 'x', 'wallet_reference' => 'bank-123', 'wallet_currency' => 'VNDX'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.wallet_reference.0', 'Mã tham chiếu giao dịch đã tồn tại.')
        ->assertJsonPath('errors.wallet_currency.0', 'Mã tiền tệ phải gồm 3 ký tự.');

    expect((float) $wallet->fresh()->balance)->toBe(0.0);
});
