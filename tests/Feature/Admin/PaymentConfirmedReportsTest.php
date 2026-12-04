<?php

use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Order\MonthlyCustomerRevenueReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * API-13: every "is it paid?" filter in the daily report, the cancellations report and the
 * monthly revenue report reads `payment_confirmed` (the `payment_status` column is never read).
 * Each test pairs one confirmed and one unconfirmed order so a filter that stops excluding the
 * confirmed one (or reads the retired column) changes the numbers.
 */
function pcrUser(array $attributes = [], bool $staff = false, ?string $role = null): User
{
    $user = User::query()->create([
        'name' => 'U '.fake()->unique()->numerify('####'),
        'username' => 'pcr-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('09########'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => $staff ? User::IS_STAFF : User::IS_USER,
        'email_verified_at' => now(),
    ]);
    $user->forceFill($attributes)->save();

    if ($role !== null) {
        $user->roles()->attach(Role::query()->firstOrCreate(['name' => $role], ['description' => $role])->id);
    }

    return $user->fresh();
}

/** `payment_status` stays `unpaid` on every row (as in production): only `payment_confirmed` tells them apart. */
function pcrOrder(User $owner, bool $confirmed, array $extra = []): Order
{
    $createdAt = $extra['created_at'] ?? now();
    unset($extra['created_at']);

    $order = Order::forceCreate(array_merge([
        'code' => 'PCR'.fake()->unique()->numerify('#######'),
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
        'payment_status' => 'unpaid',
        'payment_confirmed' => $confirmed,
        'total_amount' => 100000,
    ], $extra));
    $order->forceFill(['created_at' => $createdAt])->saveQuietly();

    return $order;
}

/** @param array<string, int>|null $balances partner code => balance; null = accountant unreachable */
function pcrAccountant(?array $balances): void
{
    if ($balances === null) {
        config(['services.accountant_sync.token' => '']);

        return;
    }

    config(['services.accountant_sync.token' => 'tok', 'brand.accountant_url' => 'http://acc.test']);
    Http::fake(['acc.test/*' => Http::response(['result' => ['balances' => $balances]])]);
}

function pcrReport(): array
{
    Sanctum::actingAs(pcrUser([], true, 'admin'));

    return test()->getJson('/api/v1/admin/daily-reports')->assertOk()->assertJsonPath('status', true)->json('result');
}

it('daily report: old unpaid orders of a pay-before customer skip confirmed ones (no accountant)', function () {
    pcrAccountant(null);
    $customer = pcrUser(['payment_before_production' => true]);
    pcrOrder($customer, false);
    pcrOrder($customer, false, ['created_at' => now()->subDays(10)]);
    pcrOrder($customer, true, ['created_at' => now()->subDays(10)]);

    $row = collect(pcrReport()['daily_news']['paying_customers'])->firstWhere('user_id', $customer->id);

    expect($row['old_unpaid_count'])->toBe(1)
        ->and($row['old_unpaid_amount'])->toBe(100000);
});

it('daily report: debt-limit FIFO list skips confirmed orders', function () {
    $customer = pcrUser(['allow_debt' => true, 'debt_limit' => 5000000]);
    pcrAccountant(['KH-'.$customer->id => 6000000]);
    $open = pcrOrder($customer, false, ['created_at' => now()->subDays(3)]);
    pcrOrder($customer, true, ['created_at' => now()->subDays(2)]);

    $row = pcrReport()['daily_news']['debt_limit']['group_5m'][0];

    expect(collect($row['unpaid_orders'])->pluck('id')->all())->toBe([$open->id]);
});

it('daily report: actionable debts (accountant balance path) count only unconfirmed orders', function () {
    $customer = pcrUser();
    pcrAccountant(['KH-'.$customer->id => 150000]);
    pcrOrder($customer, false, ['created_at' => now()->subDays(3)]);
    pcrOrder($customer, true, ['created_at' => now()->subDays(2)]);

    $row = collect(pcrReport()['daily_news']['actionable_debts'])->firstWhere('user_id', $customer->id);

    expect($row['unpaid_orders_count'])->toBe(1);
});

it('daily report: delivered-unpaid lists only unconfirmed delivered orders', function () {
    pcrAccountant(null);
    $customer = pcrUser();
    pcrOrder($customer, false, ['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()]);
    pcrOrder($customer, true, ['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()]);

    $summary = pcrReport()['reports']['delivered_unpaid']['summary'];

    expect($summary['total_count'])->toBe(1);
});

it('daily report: the cancellations report flags only confirmed orders as paid before cancel', function () {
    pcrAccountant(null);
    $customer = pcrUser();
    $paid = pcrOrder($customer, true, ['status' => Order::STATUS_CANCELLED]);
    $open = pcrOrder($customer, false, ['status' => Order::STATUS_CANCELLED]);

    $cancellations = pcrReport()['reports']['cancellations'];
    $items = collect($cancellations['items']);

    expect($items->firstWhere('id', $paid->id)['is_paid_before'])->toBeTrue()
        ->and($items->firstWhere('id', $open->id)['is_paid_before'])->toBeFalse()
        ->and($cancellations['summary']['paid_before_cancel_count'])->toBe(1)
        ->and($cancellations['summary']['unpaid_cancel_count'])->toBe(1)
        ->and($cancellations['summary']['pending_refund_value'])->toBe(100000)
        ->and($items->firstWhere('id', $paid->id))->not->toHaveKey('payment_status');
});

it('monthly revenue report splits paid and unpaid by payment_confirmed', function () {
    $dir = sys_get_temp_dir().'/pcr-monthly-'.uniqid();
    File::ensureDirectoryExists($dir.'/app');
    $this->app->useStoragePath($dir);

    try {
        $owner = pcrUser();
        $when = Carbon::now('Asia/Ho_Chi_Minh')->startOfMonth()->addDay();
        $paid = pcrOrder($owner, true, ['total_amount' => 300000, 'created_at' => $when]);
        $open = pcrOrder($owner, false, ['total_amount' => 70000, 'created_at' => $when]);

        $report = app(MonthlyCustomerRevenueReportService::class)->buildMonthlyReport($when->year, $when->month, [$owner->id]);
        $row = $report['customers'][0];
        $values = collect($row['order_values']);

        expect($row['paid_amount'])->toBe(300000)
            ->and($row['unpaid_amount'])->toBe(70000)
            ->and($report['summary']['paid_amount'])->toBe(300000)
            ->and($report['summary']['unpaid_amount'])->toBe(70000)
            ->and($values->firstWhere('id', $paid->id)['payment_confirmed'])->toBeTrue()
            ->and($values->firstWhere('id', $open->id)['payment_confirmed'])->toBeFalse()
            ->and($values->firstWhere('id', $paid->id))->not->toHaveKey('payment_status');
    } finally {
        File::deleteDirectory($dir);
    }
});
