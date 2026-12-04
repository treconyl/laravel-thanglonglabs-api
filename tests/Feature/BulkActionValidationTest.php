<?php

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function bulkCustomerWithTicket(): array
{
    $user = User::forceCreate([
        'name' => 'Bulk user', 'username' => 'bulk-user', 'email' => 'bulk-user@example.com',
        'password' => bcrypt('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_USER,
    ]);

    return [$user, Ticket::query()->create(['user_id' => $user->id, 'subject' => 'S', 'title' => 'T', 'description' => 'D', 'status' => 'open'])];
}

it('rejects a status bulk action without a status instead of leaking a PHP error', function () {
    [$user, $ticket] = bulkCustomerWithTicket();
    Sanctum::actingAs($user);

    $this->getJson("/api/v1/user/tickets?ids={$ticket->id}&action=status")
        ->assertUnprocessable()
        ->assertJsonPath('errors.status.0', 'Thiếu trạng thái cần cập nhật.');

    $this->getJson("/api/v1/user/tickets?ids={$ticket->id}&action=archive")
        ->assertUnprocessable()
        ->assertJsonPath('errors.action.0', 'Thao tác hàng loạt không hợp lệ.');

    expect($ticket->fresh()->status)->toBe('open');
});

it('still runs a valid status bulk action', function () {
    [$user, $ticket] = bulkCustomerWithTicket();
    Sanctum::actingAs($user);

    $this->getJson("/api/v1/user/tickets?ids={$ticket->id}&action=status&status=closed")
        ->assertOk()->assertJsonPath('status', true);

    expect($ticket->fresh()->status)->toBe('closed');
});
