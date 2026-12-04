<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('moves failed orders to cancelled and legacy statuses to produced, keeping fail_reason and logs', function () {
    $user = User::factory()->create(['username' => fake()->unique()->userName()]);
    $make = fn (string $status, ?string $failReason = null) => DB::table('orders')->insertGetId([
        'code' => 'OD-MIG-'.$status,
        'user_id' => $user->id,
        'status' => $status,
        'fail_reason' => $failReason,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $failed = $make('failed', 'AI timeout');
    $checked = $make('checked');
    $readyToShip = $make('ready_to_ship');
    $printing = $make(Order::STATUS_PRINTING);
    DB::table('order_status_logs')->insert(['order_id' => $checked, 'status' => 'checked', 'created_at' => now(), 'updated_at' => now()]);

    (require database_path('migrations/2026_12_03_000200_retire_failed_and_legacy_order_statuses.php'))->up();

    expect(DB::table('orders')->where('id', $failed)->first())
        ->status->toBe(Order::STATUS_CANCELLED)
        ->fail_reason->toBe('AI timeout')
        ->and(DB::table('orders')->where('id', $checked)->value('status'))->toBe(Order::STATUS_PRODUCED)
        ->and(DB::table('orders')->where('id', $readyToShip)->value('status'))->toBe(Order::STATUS_PRODUCED)
        ->and(DB::table('orders')->where('id', $printing)->value('status'))->toBe(Order::STATUS_PRINTING)
        ->and(DB::table('order_status_logs')->where('order_id', $checked)->value('status'))->toBe('checked');
});
