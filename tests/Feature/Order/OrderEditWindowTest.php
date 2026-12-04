<?php

use App\Jobs\Order\NotifyWorkshopOrderCancelJob;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createWindowCustomer(): User
{
    return User::query()->create([
        'name' => 'Edit Window Customer',
        'username' => 'edit-window-'.fake()->unique()->numerify('####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0914000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function createCustomerOrderAt(User $owner, Carbon $createdAt, string $status = Order::STATUS_CREATED): Order
{
    $order = Order::query()->create([
        'code' => 'OD'.fake()->unique()->numerify('######'),
        'user_id' => $owner->id,
        'status' => $status,
        'payment_status' => 'unpaid',
        'total_amount' => 100000,
    ]);

    $order->forceFill(['created_at' => $createdAt])->save();

    return $order;
}

it('lets a customer cancel their own created order, however old it is', function () {
    Bus::fake([NotifyWorkshopOrderCancelJob::class]);
    $user = createWindowCustomer();
    Sanctum::actingAs($user);

    // No time window any more (owner decision 2026-12-03): status `created` is the rule,
    // even after processing started.
    $order = createCustomerOrderAt($user, now()->subDays(2));
    $order->forceFill(['ai_dispatched_at' => now()->subDays(2)])->save();

    $this->postJson("/api/v1/user/orders/{$order->id}/cancel", [
        'cancel_reason' => 'Đặt nhầm sản phẩm',
    ])->assertOk()->assertJsonPath('status', true);

    expect($order->fresh()->status)->toBe(Order::STATUS_CANCELLED)
        ->and($order->fresh()->cancel_reason)->toBe('Đặt nhầm sản phẩm');

    $this->assertDatabaseHas('order_status_logs', [
        'order_id' => $order->id,
        'status' => Order::STATUS_CANCELLED,
        'user_id' => $user->id,
    ]);
});

it('blocks cancelling once the order reached printed', function () {
    $user = createWindowCustomer();
    Sanctum::actingAs($user);

    $order = createCustomerOrderAt($user, now(), Order::STATUS_PRINTED);

    $this->postJson("/api/v1/user/orders/{$order->id}/cancel", [
        'cancel_reason' => 'Đã vào in',
    ])->assertOk()->assertJsonPath('status', false);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTED);
});

it('requires a cancel reason', function () {
    $user = createWindowCustomer();
    Sanctum::actingAs($user);
    $order = createCustomerOrderAt($user, now());

    $this->postJson("/api/v1/user/orders/{$order->id}/cancel", [])
        ->assertStatus(422);
});

it('does not let a customer cancel another user order', function () {
    $owner = createWindowCustomer();
    $other = createWindowCustomer();
    Sanctum::actingAs($other);

    $order = createCustomerOrderAt($owner, now());

    $this->postJson("/api/v1/user/orders/{$order->id}/cancel", [
        'cancel_reason' => 'Không phải đơn của tôi',
    ])->assertNotFound()->assertJsonPath('status', false);

    expect($order->fresh()->status)->toBe(Order::STATUS_CREATED);
});

it('gates update by processing state and cancel by status, never by age', function () {
    $user = createWindowCustomer();

    $old = createCustomerOrderAt($user, now()->subDays(2));
    $dispatched = createCustomerOrderAt($user, now()->subDays(2));
    $dispatched->forceFill(['ai_dispatched_at' => now()])->save();
    $printing = createCustomerOrderAt($user, now(), Order::STATUS_PRINTING);
    $printed = createCustomerOrderAt($user, now(), Order::STATUS_PRINTED);

    expect($user->can('update', $old))->toBeTrue()
        ->and($user->can('cancel', $old))->toBeTrue()
        ->and($user->can('update', $dispatched))->toBeFalse()
        ->and($user->can('cancel', $dispatched))->toBeTrue()
        ->and($user->can('update', $printing))->toBeFalse()
        ->and($user->can('cancel', $printing))->toBeTrue()
        ->and($user->can('cancel', $printed))->toBeFalse();
});

it('exposes can_edit / can_cancel without any countdown fields', function () {
    $user = createWindowCustomer();
    Sanctum::actingAs($user);

    $dispatched = createCustomerOrderAt($user, now()->subDays(2));
    $dispatched->forceFill(['ai_dispatched_at' => now()])->save();
    $printed = createCustomerOrderAt($user, now(), Order::STATUS_PRINTED);

    $this->getJson("/api/v1/user/orders/{$dispatched->id}")
        ->assertOk()
        ->assertJsonPath('result.can_edit', false)
        ->assertJsonPath('result.can_cancel', true)
        ->assertJsonMissingPath('result.editable_until')
        ->assertJsonMissingPath('result.edit_seconds_remaining');

    $this->getJson("/api/v1/user/orders/{$printed->id}")
        ->assertOk()
        ->assertJsonPath('result.can_edit', false)
        ->assertJsonPath('result.can_cancel', false);
});
