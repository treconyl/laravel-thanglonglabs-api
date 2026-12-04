<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function createOrderAt(Carbon $createdAt): Order
{
    $owner = User::query()->create([
        'name' => 'Date Scope User',
        'username' => 'date-scope-'.fake()->unique()->numerify('####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0913000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    $order = Order::query()->create([
        'code' => 'OD'.fake()->unique()->numerify('######'),
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'paid',
        'total_amount' => 100000,
    ]);

    $order->forceFill(['created_at' => $createdAt])->save();

    return $order;
}

it('includes orders created any time during the end day when start and end are the same date', function () {
    $today = Carbon::today();

    $morning = createOrderAt($today->copy()->setTime(0, 5));
    $noon = createOrderAt($today->copy()->setTime(12, 0));
    $night = createOrderAt($today->copy()->setTime(23, 59));
    $yesterday = createOrderAt($today->copy()->subDay()->setTime(12, 0));

    $ids = Order::query()
        ->date($today->toDateString(), $today->toDateString())
        ->pluck('id');

    expect($ids)->toContain($morning->id)
        ->and($ids)->toContain($noon->id)
        ->and($ids)->toContain($night->id)
        ->and($ids)->not->toContain($yesterday->id);
});

it('spans the full 48h from start of yesterday to end of today', function () {
    $today = Carbon::today();
    $yesterday = $today->copy()->subDay();

    $yesterdayMorning = createOrderAt($yesterday->copy()->setTime(0, 1));
    $todayNight = createOrderAt($today->copy()->setTime(23, 58));
    $twoDaysAgo = createOrderAt($today->copy()->subDays(2)->setTime(12, 0));
    $tomorrow = createOrderAt($today->copy()->addDay()->setTime(0, 30));

    $ids = Order::query()
        ->date($yesterday->toDateString(), $today->toDateString())
        ->pluck('id');

    expect($ids)->toContain($yesterdayMorning->id)
        ->and($ids)->toContain($todayNight->id)
        ->and($ids)->not->toContain($twoDaysAgo->id)
        ->and($ids)->not->toContain($tomorrow->id);
});

it('includes orders through the end of the day for an open-ended end_date filter', function () {
    $today = Carbon::today();

    $todayNight = createOrderAt($today->copy()->setTime(23, 45));
    $tomorrow = createOrderAt($today->copy()->addDay()->setTime(1, 0));

    $ids = Order::query()
        ->date(null, $today->toDateString())
        ->pluck('id');

    expect($ids)->toContain($todayNight->id)
        ->and($ids)->not->toContain($tomorrow->id);
});
