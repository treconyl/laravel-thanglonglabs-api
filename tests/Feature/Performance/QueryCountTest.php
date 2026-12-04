<?php

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * N+1 guard: the number of queries of a list endpoint must not grow with the number of rows.
 */
function qcUser(string $isStaff = User::IS_USER, ?string $role = null, array $attributes = []): User
{
    $user = User::query()->create(array_merge([
        'name' => 'QC '.fake()->unique()->numerify('######'),
        'username' => 'qc-'.fake()->unique()->numerify('######'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('09########'),
        'password' => 'password123',
        'status' => User::ACTIVE,
        'is_staff' => $isStaff,
        'email_verified_at' => now(),
    ], $attributes));

    if ($role !== null) {
        $user->roles()->attach(Role::query()->firstOrCreate(['name' => $role], ['description' => $role])->id);
    }

    return $user->fresh();
}

/** One order with two items, each item with its own product + category and a print confirmer. */
function qcOrder(User $owner, array $attributes = []): Order
{
    $order = Order::forceCreate(array_merge([
        'user_id' => $owner->id,
        'code' => 'QC'.fake()->unique()->numerify('########'),
        'status' => Order::STATUS_CREATED,
        'total_amount' => 100000,
    ], $attributes));

    foreach ([1, 2] as $i) {
        $suffix = fake()->unique()->numerify('######');
        $category = ProductCategory::query()->create(['code' => 'C'.$suffix, 'name' => 'Loại '.$suffix, 'is_active' => true]);
        $type = ['code' => 'T'.$suffix, 'name' => 'Kiểu '.$suffix, 'is_active' => true];
        $product = Product::query()->create([
            'product_category_id' => $category->id,
            'face_type_id' => FaceType::query()->create($type)->id,
            'frame_group_id' => FrameGroup::query()->create($type)->id,
            'frame_type_id' => FrameType::query()->create($type)->id,
            'code' => 'P'.$suffix,
            'name' => 'Sản phẩm '.$suffix,
            'width_cm' => 20,
            'height_cm' => 30,
            'price' => 1000,
            'quantity' => 1,
        ]);
        OrderItem::forceCreate([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_code' => $product->code,
            'product_name' => $product->name,
            'quantity' => 1,
            'line_total' => 1000,
            'print_confirmed_by' => qcUser(User::IS_STAFF)->id,
        ]);
    }

    return $order;
}

/** @return array{0: int, 1: array<string, mixed>} */
function qcGet(string $url, User $as): array
{
    Sanctum::actingAs($as->fresh());
    test()->getJson($url)->assertOk(); // warm-up: first-request caches are not part of the measure
    Sanctum::actingAs($as->fresh());
    DB::flushQueryLog();
    DB::enableQueryLog();
    $json = test()->getJson($url)->assertOk()->json();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return [$count, $json];
}

it('admin order list: query count does not grow with the number of orders', function () {
    $admin = qcUser(User::IS_STAFF, 'admin');
    qcOrder(qcUser());
    qcOrder(qcUser());
    [$two] = qcGet('/api/v1/admin/orders?per_page=50', $admin);

    foreach (range(1, 4) as $i) {
        qcOrder(qcUser());
    }
    [$six, $json] = qcGet('/api/v1/admin/orders?per_page=50', $admin);

    expect($json['data'])->toHaveCount(6)
        ->and($json['data'][0]['items'][0]['product']['category_name'])->toStartWith('Loại ')
        ->and($json['data'][0]['items'][0]['print_confirmed_by_name'])->toStartWith('QC ')
        ->and($six)->toBe($two);
});

it('user order list: query count does not grow with the number of orders', function () {
    $owner = qcUser();
    qcOrder($owner);
    qcOrder($owner);
    [$two] = qcGet('/api/v1/user/orders', $owner);

    foreach (range(1, 4) as $i) {
        qcOrder($owner);
    }
    [$six, $json] = qcGet('/api/v1/user/orders', $owner);

    expect($json['data'])->toHaveCount(6)->and($six)->toBe($two);
});

it('admin order detail: query count does not grow with the number of items', function () {
    $admin = qcUser(User::IS_STAFF, 'admin');
    $small = qcOrder(qcUser());
    $big = qcOrder(qcUser());
    foreach ($small->items()->get() as $item) {
        foreach (range(1, 3) as $i) {
            $copy = $item->replicate();
            $copy->order_id = $big->id;
            $copy->save();
        }
    }

    [$few] = qcGet("/api/v1/admin/orders/{$small->id}", $admin);
    [$many, $json] = qcGet("/api/v1/admin/orders/{$big->id}", $admin);

    expect($json['result']['order']['items'])->toHaveCount(8)->and($many)->toBeLessThanOrEqual($few);
});

it('admin customer list: remaining_rush comes from one query and keeps its value', function () {
    $admin = qcUser(User::IS_STAFF, 'admin');
    $busy = qcUser(attributes: ['rush_limit' => 5]);
    qcOrder($busy, ['rush' => true]);
    qcOrder($busy, ['rush' => true]);
    qcOrder($busy, ['rush' => true, 'status' => Order::STATUS_CANCELLED]);
    qcOrder($busy, ['rush' => true, 'is_staff_rush' => true]);
    [$few] = qcGet('/api/v1/admin/customer?per_page=50', $admin);

    foreach (range(1, 4) as $i) {
        qcUser();
    }
    [$many, $json] = qcGet('/api/v1/admin/customer?per_page=50', $admin);

    $row = collect($json['data'])->firstWhere('id', $busy->id);
    expect($row['remaining_rush'])->toBe(3)
        ->and($row['remaining_rush'])->toBe($busy->fresh()->remaining_rush)
        ->and($many)->toBe($few);
});

it('daily report: debt and inactive sections do not query once per customer', function () {
    $admin = qcUser(User::IS_STAFF, 'admin');
    config(['services.accountant_sync.token' => 'test-token', 'brand.accountant_url' => 'http://accountant.test']);

    $balances = [];
    $idleDebtor = function (int $i) use (&$balances): array {
        $code = 'QCKH'.$i;
        $owner = qcUser(attributes: ['customer_code' => $code, 'allow_debt' => true, 'debt_limit' => 5000000]);
        $member = qcUser(attributes: ['parent_user_id' => $owner->id]);
        $older = qcOrder($owner, ['total_amount' => 3000000]);
        $older->forceFill(['created_at' => now()->subDays(40)])->saveQuietly();
        $newer = qcOrder($member, ['total_amount' => 4000000]);
        $newer->forceFill(['created_at' => now()->subDays(20)])->saveQuietly();
        $balances[$code] = 6000000;

        return [$owner, $newer];
    };

    [$owner, $latest] = $idleDebtor(1);
    Http::fake(function () use (&$balances) {
        return Http::response(['result' => ['balances' => $balances]]);
    });
    [$one] = qcGet('/api/v1/admin/daily-reports', $admin);

    $idleDebtor(2);
    $idleDebtor(3);
    [$three, $json] = qcGet('/api/v1/admin/daily-reports', $admin);

    $news = $json['result']['daily_news'];
    $idle = collect($news['inactive_7_days'])->firstWhere('user_id', $owner->id);
    $actionable = collect($news['actionable_debts'])->firstWhere('user_id', $owner->id);

    // FIFO: 6.000.000 of debt covers both orders of the studio (owner + staff member).
    expect($idle['last_order_id'])->toBe($latest->id)
        ->and($actionable['total_debt'])->toBe(6000000)
        ->and(implode(' ', $actionable['reasons']))->toContain('40 ngày')
        ->and($three)->toBe($one);
});

it('overdue scan alerts: query count does not grow with the number of items', function () {
    $admin = qcUser(User::IS_STAFF, 'admin');
    $overdue = function (): void {
        $order = qcOrder(qcUser());
        $order->items()->update(['print_confirmed_by' => null]);
        $order->forceFill(['created_at' => now()->subHours(48)])->saveQuietly();
    };

    $overdue();
    $overdue();
    [$two] = qcGet('/api/v1/admin/orders/overdue-scan-alerts', $admin);
    $overdue();
    $overdue();
    [$four] = qcGet('/api/v1/admin/orders/overdue-scan-alerts', $admin);

    expect($four)->toBe($two);
});
