<?php

use App\Models\Order;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * `?ids=..&action=delete|status` used to run on any id: a customer could delete other customers'
 * tickets, and the admin order list bypassed the status / delete guards.
 */
function baoUser(string $isStaff = User::IS_USER, ?string $roleName = null): User
{
    $user = User::query()->create([
        'name' => 'U '.fake()->unique()->numerify('####'),
        'username' => 'bao-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('09########'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'email_verified_at' => now(),
    ]);

    if ($roleName !== null) {
        $user->roles()->attach(Role::query()->firstOrCreate(['name' => $roleName], ['description' => $roleName])->id);
    }

    return $user->fresh();
}

function baoTicket(User $owner): Ticket
{
    return Ticket::query()->create(['user_id' => $owner->id, 'subject' => 'S', 'title' => 'T', 'description' => 'D', 'status' => 'open']);
}

it('lets a customer bulk-delete only its own tickets', function () {
    $me = baoUser();
    $mine = baoTicket($me);
    $theirs = baoTicket(baoUser());

    Sanctum::actingAs($me);
    $this->getJson("/api/v1/user/tickets?ids={$mine->id},{$theirs->id}&action=delete")->assertOk();

    expect(Ticket::query()->find($mine->id))->toBeNull()
        ->and(Ticket::query()->find($theirs->id))->not->toBeNull();
});

it('does not bulk-delete orders through the admin order list', function () {
    $order = Order::forceCreate([
        'user_id' => baoUser()->id,
        'code' => 'BAO'.fake()->unique()->numerify('######'),
        'status' => Order::STATUS_PRINTED,
        'total_amount' => 100000,
    ]);

    Sanctum::actingAs(baoUser(User::IS_STAFF, 'admin'));
    $this->getJson("/api/v1/admin/orders?ids={$order->id}&action=delete")->assertOk();

    expect(Order::query()->find($order->id))->not->toBeNull();
});
