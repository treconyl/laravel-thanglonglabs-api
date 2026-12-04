<?php

use App\Jobs\CancelAccountantOrderJob;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * Cancelling an order that already has an SO tells the accountant (POST /api/order-cancel,
 * docs/handover/accountant-order-cancel.md); answers only an accountant can fix raise an alert.
 */
beforeEach(function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'cancel-token');
    Config::set('services.accountant_sync.token_header', 'X-WORKSHOP-TOKEN');
});

function cancelTestOrder(array $attributes = []): Order
{
    $owner = User::query()->create([
        'name' => 'Shop', 'username' => 'cao-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(), 'phone' => fake()->unique()->numerify('09########'),
        'password' => Hash::make('password123'), 'status' => User::ACTIVE, 'is_staff' => User::IS_USER,
    ]);

    return Order::forceCreate(array_merge([
        'user_id' => $owner->id,
        'code' => 'CAO'.fake()->unique()->numerify('#####'),
        'status' => Order::STATUS_PRINTED,
        'total_amount' => 100000,
    ], $attributes));
}

it('dispatches the cancel job only when a synced order becomes cancelled', function () {
    Bus::fake();

    $synced = cancelTestOrder(['accountant_synced_at' => now()]);
    $notSynced = cancelTestOrder();
    $syncedButMoving = cancelTestOrder(['accountant_synced_at' => now()]);

    $synced->update(['status' => Order::STATUS_CANCELLED]);
    $notSynced->update(['status' => Order::STATUS_CANCELLED]);
    $syncedButMoving->update(['status' => Order::STATUS_IN_PRODUCTION]);

    Bus::assertDispatchedTimes(CancelAccountantOrderJob::class, 1);
    Bus::assertDispatched(CancelAccountantOrderJob::class, fn ($job) => $job->orderId === $synced->id);
});

it('posts the order code and reason with the sync token', function () {
    Http::fake(['accountant.test/api/order-cancel' => Http::response(['status' => true, 'message' => 'ok', 'result' => ['action' => 'cancelled']])]);
    $order = cancelTestOrder(['status' => Order::STATUS_CANCELLED, 'cancel_reason' => 'Khách đổi ý', 'accountant_synced_at' => now()]);

    (new CancelAccountantOrderJob($order->id))->handle();

    Http::assertSent(fn (Request $r) => $r->url() === 'http://accountant.test/api/order-cancel'
        && $r->header('X-WORKSHOP-TOKEN')[0] === 'cancel-token'
        && $r['order'] === ['code' => $order->code]
        && $r['reason'] === 'Khách đổi ý');
    expect(DB::table('system_alerts')->count())->toBe(0);
});

it('raises a staff alert for answers that need an accountant', function (array $body, int $httpStatus, bool $throws) {
    Http::fake(['accountant.test/*' => Http::response($body, $httpStatus)]);
    $order = cancelTestOrder(['status' => Order::STATUS_CANCELLED, 'accountant_synced_at' => now()]);

    $run = fn () => (new CancelAccountantOrderJob($order->id))->handle();
    $throws ? expect($run)->toThrow(RuntimeException::class) : $run();

    expect(DB::table('system_alerts')->where('source', CancelAccountantOrderJob::ALERT_SOURCE)->where('order_code', $order->code)->count())->toBe(1);
})->with([
    'needs_credit_note' => [['status' => true, 'message' => 'HD đã duyệt', 'result' => ['action' => 'needs_credit_note']], 200, false],
    'needs_manual_review' => [['status' => true, 'message' => 'SO đã gộp', 'result' => ['action' => 'needs_manual_review']], 200, false],
    'period locked (retried)' => [['status' => false, 'message' => 'ĐÃ KHÓA SỔ', 'result' => []], 423, true],
]);

it('retries on a 500 without alerting, and does nothing for a restored order', function () {
    Http::fake(['accountant.test/*' => Http::response(['status' => false, 'message' => 'boom'], 500)]);
    $order = cancelTestOrder(['status' => Order::STATUS_CANCELLED, 'accountant_synced_at' => now()]);

    expect(fn () => (new CancelAccountantOrderJob($order->id))->handle())->toThrow(RuntimeException::class);
    expect(DB::table('system_alerts')->count())->toBe(0);

    $restored = cancelTestOrder(['status' => Order::STATUS_PRINTING, 'accountant_synced_at' => now()]);
    (new CancelAccountantOrderJob($restored->id))->handle();
    Http::assertSentCount(1);
});
