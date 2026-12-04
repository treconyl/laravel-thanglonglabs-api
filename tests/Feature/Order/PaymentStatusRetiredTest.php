<?php

use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\Role;
use App\Models\User;
use App\Services\Notifications\UserNotificationService;
use App\Support\CustomerPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * API-13 (readers use `payment_confirmed`, `payment_status` is write-only) and API-23
 * (`status_label` on status logs, staff-only `fail_reason` on the list).
 */
function psrUser(string $isStaff = User::IS_USER, ?string $role = null): User
{
    $user = User::query()->create([
        'name' => 'U '.fake()->unique()->numerify('####'),
        'username' => 'psr-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('09########'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'email_verified_at' => now(),
    ]);

    if ($role !== null) {
        $user->roles()->attach(Role::query()->firstOrCreate(['name' => $role], ['description' => $role])->id);
    }

    return $user->fresh();
}

function psrOrder(User $owner, array $extra = []): Order
{
    return Order::forceCreate(array_merge([
        'code' => 'PSR'.fake()->unique()->numerify('#######'),
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'unpaid',
        'total_amount' => 100000,
    ], $extra));
}

it('has no payment_status key on the order detail, list and a status label on every log row', function () {
    $owner = psrUser();
    $order = psrOrder($owner);
    OrderStatusLog::create(['order_id' => $order->id, 'status' => Order::STATUS_PRINTING, 'note' => 'a']);
    OrderStatusLog::create(['order_id' => $order->id, 'status' => 'checked', 'note' => 'legacy key still in meta']);
    OrderStatusLog::create(['order_id' => $order->id, 'status' => 'long_gone_status', 'note' => 'unknown key']);

    Sanctum::actingAs($owner);

    $detail = $this->getJson('/api/v1/user/orders/'.$order->id)->assertOk();
    expect($detail->json('result'))->not->toHaveKey('payment_status');

    $logs = collect($detail->json('result.status_logs'));
    expect($logs->firstWhere('status', Order::STATUS_PRINTING)['status_label'])->toBe(Order::statusLabel(Order::STATUS_PRINTING))
        ->and($logs->firstWhere('status', 'checked')['status_label'])->toBe(Order::statusLabel('checked'))
        ->and($logs->firstWhere('status', 'long_gone_status')['status_label'])->toBe('long_gone_status');

    $list = $this->getJson('/api/v1/user/orders')->assertOk();
    expect($list->json('data.0'))->not->toHaveKey('payment_status');
});

it('gives the real fail_reason to staff and a fixed sentence to customers (list, detail, notification)', function () {
    $owner = psrUser();
    $order = psrOrder($owner, ['fail_reason' => 'AI timeout internals']);
    $clean = psrOrder($owner);

    Sanctum::actingAs(psrUser(User::IS_STAFF, 'admin'));
    $staffList = collect($this->getJson('/api/v1/admin/orders')->assertOk()->json('data'));
    expect($staffList->firstWhere('id', $order->id)['fail_reason'])->toBe('AI timeout internals');
    $this->getJson('/api/v1/admin/orders/'.$order->id)->assertOk()->assertJsonPath('result.order.fail_reason', 'AI timeout internals');

    Sanctum::actingAs($owner);
    $customerList = collect($this->getJson('/api/v1/user/orders')->assertOk()->json('data'));
    expect($customerList->firstWhere('id', $order->id)['fail_reason'])->toBe(Order::FAIL_REASON_CUSTOMER_TEXT)
        ->and($customerList->firstWhere('id', $clean->id)['fail_reason'])->toBeNull();
    $this->getJson('/api/v1/user/orders/'.$order->id)->assertOk()->assertJsonPath('result.fail_reason', Order::FAIL_REASON_CUSTOMER_TEXT);
    $this->getJson('/api/v1/user/orders/'.$clean->id)->assertOk()->assertJsonPath('result.fail_reason', null);

    app(UserNotificationService::class)->orderStatusChanged($order->load('user'), Order::STATUS_CANCELLED);
    $body = (string) $owner->notifications()->get()->pluck('data.message')->first(fn ($m) => str_contains($m, 'đã hủy'));
    expect($body)->toContain(Order::FAIL_REASON_CUSTOMER_TEXT)->not->toContain('AI timeout internals');
});

it('counts only non-cancelled, not-yet-confirmed orders as debt, with and without the accountant', function () {
    $owner = psrUser();
    psrOrder($owner, ['total_amount' => 100000, 'payment_confirmed' => true]);
    psrOrder($owner, ['total_amount' => 50000]);
    psrOrder($owner, ['total_amount' => 900000, 'status' => Order::STATUS_CANCELLED]);

    // Accountant unreachable: fallback path.
    config(['services.accountant_sync.token' => '']);
    expect(CustomerPolicy::for($owner)->currentOutstandingDebt())->toBe(50000);

    // Accountant reachable: closing balance 1,000,000 + pending web orders not yet invoiced.
    config(['services.accountant_sync.token' => 'tok', 'brand.accountant_url' => 'http://acc.test']);
    Http::fake(['*' => Http::response(['result' => ['totals' => ['closing_balance' => 1000000]]])]);
    expect(CustomerPolicy::for($owner)->currentOutstandingDebt())->toBe(1050000);
});

it('splits the admin overview paid and unpaid KPIs by payment_confirmed', function () {
    $dir = sys_get_temp_dir().'/psr-rev-'.uniqid();
    File::ensureDirectoryExists($dir.'/app');
    $this->app->useStoragePath($dir);

    try {
        $customer = psrUser();
        psrOrder($customer, ['total_amount' => 300000, 'payment_confirmed' => true]);
        psrOrder($customer, ['total_amount' => 70000]);

        Sanctum::actingAs(psrUser(User::IS_STAFF, User::ROLE_SUPER_ADMIN));
        $token = $this->postJson('/api/v1/admin/overview', [
            'action' => 'setup', 'password' => 'long-enough-1', 'password_confirmation' => 'long-enough-1',
        ])->assertOk()->json('revenue_token');

        $result = $this->withHeader('X-Revenue-Token', $token)->getJson('/api/v1/admin/overview?range=year')
            ->assertOk()->json('result');
        $kpis = $result['kpis'];

        // Debt aging skips the confirmed order (P8b).
        expect($result['finance']['debt_aging']['under_7_days'])->toBe(70000);

        expect($kpis['paid_orders'])->toBe(1)
            ->and($kpis['paid_amount'])->toBe(300000)
            ->and($kpis['unpaid_orders'])->toBe(1)
            ->and($kpis['unpaid_amount'])->toBe(70000);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('derives the daily-report order rows from payment_confirmed', function () {
    Http::fake();
    $customer = psrUser();
    $paid = psrOrder($customer, ['notes' => 'in mẫu', 'payment_confirmed' => true]);
    $open = psrOrder($customer, ['notes' => 'in mẫu']);

    Sanctum::actingAs(psrUser(User::IS_STAFF, 'admin'));
    $items = collect($this->getJson('/api/v1/admin/daily-reports')->assertOk()->json('result.daily_news.sample_orders.items'));

    expect($items->firstWhere('id', $paid->id)['payment_status'])->toBe('paid')
        ->and($items->firstWhere('id', $open->id)['payment_status'])->toBe('unpaid');
});

it('says "please pay" or "paid" in the order-created notification from payment_confirmed', function () {
    $owner = psrUser();
    $open = psrOrder($owner);
    $paid = psrOrder($owner, ['payment_confirmed' => true]);

    $service = app(UserNotificationService::class);
    $service->orderCreated($open->load('user'));
    $service->orderCreated($paid->load('user'));

    $bodies = $owner->notifications()->get()->pluck('data.message');
    expect($bodies->contains(fn ($m) => str_contains($m, 'vui lòng thanh toán')))->toBeTrue()
        ->and($bodies->contains(fn ($m) => str_contains($m, 'Đơn đã được thanh toán')))->toBeTrue();
});

it('busts the overview cache when payment_confirmed flips', function () {
    $order = psrOrder(psrUser());
    $before = (int) cache()->get('admin_overview_stats_version', 1);

    $order->forceFill(['payment_confirmed' => true])->save();

    expect((int) cache()->get('admin_overview_stats_version', 1))->toBeGreaterThan($before);
});
