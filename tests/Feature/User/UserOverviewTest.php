<?php

use App\Models\Order;
use App\Models\User;
use App\Models\Wallet\Transaction;
use App\Models\Wallet\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeOverviewOwner(): User
{
    return User::query()->create([
        'name' => 'Owner '.fake()->unique()->numerify('###'),
        'username' => 'owner-'.fake()->unique()->numerify('####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0901###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function makeOverviewStaff(User $owner): User
{
    return User::query()->create([
        'parent_user_id' => $owner->id,
        'name' => 'Staff '.fake()->unique()->numerify('###'),
        'username' => 'staff-'.fake()->unique()->numerify('####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0902###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);
}

function makeUserOverviewOrder(User $user, string $status): Order
{
    return Order::query()->create([
        'code' => 'OV-'.fake()->unique()->numerify('######'),
        'user_id' => $user->id,
        'status' => $status,
        'total_amount' => 100000,
    ]);
}

it('requires authentication', function () {
    $this->getJson('/api/v1/user/overview')->assertUnauthorized();
});

it('returns real finance and order stats for an owner', function () {
    $owner = makeOverviewOwner();

    // UserObserver đã tạo sẵn ví khi tạo user → cập nhật số dư.
    Wallet::query()->where('user_id', $owner->id)->update(['balance' => 500000]);

    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'deposit', 'status' => 'completed', 'amount' => 300000]);
    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'deposit', 'status' => 'completed', 'amount' => 200000]);
    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'deposit', 'status' => 'pending', 'amount' => 999000]); // bỏ qua
    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'withdraw', 'status' => 'completed', 'amount' => 120000]);

    // 2 người được owner giới thiệu
    User::query()->create(['name' => 'Ref A', 'username' => 'refa-'.fake()->unique()->numerify('###'), 'email' => fake()->unique()->safeEmail(), 'phone' => fake()->unique()->numerify('0903###'), 'password' => Hash::make('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_USER, 'referred_by_id' => $owner->id]);
    User::query()->create(['name' => 'Ref B', 'username' => 'refb-'.fake()->unique()->numerify('###'), 'email' => fake()->unique()->safeEmail(), 'phone' => fake()->unique()->numerify('0904###'), 'password' => Hash::make('x'), 'status' => User::ACTIVE, 'is_staff' => User::IS_USER, 'referred_by_id' => $owner->id]);

    makeUserOverviewOrder($owner, Order::STATUS_CREATED);       // đang xử lý
    makeUserOverviewOrder($owner, Order::STATUS_IN_PRODUCTION);  // đang xử lý
    makeUserOverviewOrder($owner, Order::STATUS_DELIVERED);      // đã giao
    makeUserOverviewOrder($owner, Order::STATUS_CANCELLED);      // kết thúc

    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/user/overview')
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.can_view_finance', true)
        ->assertJsonPath('result.wallet_amount', 500000)
        ->assertJsonPath('result.total_amount_deposited', 500000)
        ->assertJsonPath('result.total_amount_spent', 120000)
        ->assertJsonPath('result.referred_count', 2)
        ->assertJsonPath('result.total_orders', 4)
        ->assertJsonPath('result.processing_orders', 2)
        ->assertJsonPath('result.delivered_orders', 1);
});

it('hides finance from staff subaccounts but still scopes their orders', function () {
    $owner = makeOverviewOwner();
    $staff = makeOverviewStaff($owner);

    Wallet::query()->where('user_id', $owner->id)->update(['balance' => 777000]);
    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'deposit', 'status' => 'completed', 'amount' => 777000]);

    makeUserOverviewOrder($owner, Order::STATUS_CREATED);  // của owner — staff không thấy
    makeUserOverviewOrder($owner, Order::STATUS_CREATED);  // của owner — staff không thấy
    makeUserOverviewOrder($staff, Order::STATUS_CREATED);  // của staff — staff thấy

    Sanctum::actingAs($staff);

    $this->getJson('/api/v1/user/overview')
        ->assertOk()
        ->assertJsonPath('result.can_view_finance', false)
        ->assertJsonPath('result.wallet_amount', 0)
        ->assertJsonPath('result.total_amount_deposited', 0)
        ->assertJsonPath('result.total_orders', 1)
        ->assertJsonPath('result.processing_orders', 1);
});

it('không còn trả về các khoá đã bị xoá', function () {
    Sanctum::actingAs(makeOverviewOwner());

    $this->getJson('/api/v1/user/overview')
        ->assertOk()
        ->assertJsonMissingPath('result.promotional_amount')
        ->assertJsonMissingPath('result.referral_amount')
        ->assertJsonMissingPath('result.total_key_api')
        // referred_count là dữ liệu thật — phải còn.
        ->assertJsonPath('result.referred_count', 0);
});

it('mặc định range = 30d và trả đủ 30 bucket ngày', function () {
    Sanctum::actingAs(makeOverviewOwner());

    $response = $this->getJson('/api/v1/user/overview')->assertOk();

    $response
        ->assertJsonPath('result.range.key', '30d')
        ->assertJsonPath('result.range.label', '30 ngày qua')
        ->assertJsonPath('result.range.bucket', 'day')
        ->assertJsonPath('result.range.start_date', now()->startOfDay()->subDays(29)->toDateString())
        ->assertJsonPath('result.range.end_date', now()->toDateString())
        ->assertJsonCount(30, 'result.order_series')
        ->assertJsonCount(30, 'result.money_series');
});

it('range=7d trả 7 bucket ngày liên tục và lấp đầy ngày trống bằng 0', function () {
    $owner = makeOverviewOwner();
    Sanctum::actingAs($owner);

    // Chỉ có đơn hôm nay → 6 bucket còn lại phải là 0, không được thiếu phần tử.
    makeUserOverviewOrder($owner, Order::STATUS_CREATED);

    $response = $this->getJson('/api/v1/user/overview?range=7d')->assertOk();

    $response
        ->assertJsonPath('result.range.key', '7d')
        ->assertJsonPath('result.range.bucket', 'day')
        ->assertJsonCount(7, 'result.order_series');

    $series = $response->json('result.order_series');

    // Liên tục & tăng dần: mỗi bucket cách nhau đúng 1 ngày.
    $expected = collect(range(6, 0))->map(fn (int $back) => now()->startOfDay()->subDays($back)->toDateString())->all();
    expect(array_column($series, 'bucket'))->toBe($expected);

    // 6 ngày đầu rỗng → 0, ngày cuối có 1 đơn.
    foreach (array_slice($series, 0, 6) as $point) {
        expect($point['total'])->toBe(0)
            ->and($point['delivered'])->toBe(0);
    }
    expect(end($series)['total'])->toBe(1);
});

it('range=12m trả 12 bucket tháng', function () {
    Sanctum::actingAs(makeOverviewOwner());

    $response = $this->getJson('/api/v1/user/overview?range=12m')->assertOk();

    $response
        ->assertJsonPath('result.range.key', '12m')
        ->assertJsonPath('result.range.label', '12 tháng qua')
        ->assertJsonPath('result.range.bucket', 'month')
        ->assertJsonPath('result.range.start_date', now()->startOfMonth()->subMonths(11)->toDateString())
        ->assertJsonPath('result.range.end_date', now()->endOfMonth()->toDateString())
        ->assertJsonCount(12, 'result.order_series');

    $series = $response->json('result.order_series');
    expect($series[0]['bucket'])->toBe(now()->startOfMonth()->subMonths(11)->format('Y-m'))
        ->and(end($series)['bucket'])->toBe(now()->format('Y-m'));
});

it('range không hợp lệ trả 422 kèm thông báo tiếng Việt', function () {
    Sanctum::actingAs(makeOverviewOwner());

    $this->getJson('/api/v1/user/overview?range=99y')
        ->assertStatus(422)
        ->assertJsonValidationErrors('range');
});

it('order_series đếm đúng số đơn tạo hôm nay và phần đã giao', function () {
    $owner = makeOverviewOwner();
    Sanctum::actingAs($owner);

    makeUserOverviewOrder($owner, Order::STATUS_CREATED);
    makeUserOverviewOrder($owner, Order::STATUS_CREATED);
    makeUserOverviewOrder($owner, Order::STATUS_DELIVERED);

    $series = $this->getJson('/api/v1/user/overview?range=7d')->assertOk()->json('result.order_series');
    $today = end($series);

    expect($today['bucket'])->toBe(now()->toDateString())
        ->and($today['total'])->toBe(3)      // delivered ⊆ total
        ->and($today['delivered'])->toBe(1);
});

it('order_series bỏ qua đơn nằm ngoài khoảng thời gian', function () {
    $owner = makeOverviewOwner();
    Sanctum::actingAs($owner);

    makeUserOverviewOrder($owner, Order::STATUS_CREATED);
    $old = makeUserOverviewOrder($owner, Order::STATUS_CREATED);
    $old->forceFill(['created_at' => now()->subDays(40)])->save();

    $response = $this->getJson('/api/v1/user/overview?range=7d')->assertOk();

    // Thẻ tổng là ALL-TIME nên vẫn đếm cả đơn cũ...
    $response->assertJsonPath('result.total_orders', 2);

    // ...nhưng chuỗi 7 ngày chỉ chứa đơn trong kỳ.
    $series = $response->json('result.order_series');
    expect(array_sum(array_column($series, 'total')))->toBe(1);
});

it('order_status_breakdown phủ đủ mọi trạng thái trong statusMeta theo đúng thứ tự pipeline', function () {
    $owner = makeOverviewOwner();
    Sanctum::actingAs($owner);

    makeUserOverviewOrder($owner, Order::STATUS_DELIVERED);
    makeUserOverviewOrder($owner, Order::STATUS_DELIVERED);
    makeUserOverviewOrder($owner, Order::STATUS_CREATED);

    $breakdown = $this->getJson('/api/v1/user/overview')->assertOk()->json('result.order_status_breakdown');

    // Khung lấy từ nguồn chuẩn duy nhất Order::statusMeta() → tự đồng bộ khi pipeline đổi.
    expect(array_column($breakdown, 'status'))->toBe(array_keys(Order::statusMeta()));

    $byStatus = collect($breakdown)->keyBy('status');
    expect($byStatus[Order::STATUS_DELIVERED]['count'])->toBe(2)
        ->and($byStatus[Order::STATUS_CREATED]['count'])->toBe(1)
        ->and($byStatus[Order::STATUS_CANCELLED]['count'])->toBe(0)
        ->and($byStatus[Order::STATUS_DELIVERED]['label'])->toBe(Order::statusLabel(Order::STATUS_DELIVERED));
});

it('subaccount nhận money_series rỗng nhưng vẫn có chuỗi đơn hàng của chính mình', function () {
    $owner = makeOverviewOwner();
    $staff = makeOverviewStaff($owner);

    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'deposit', 'status' => 'completed', 'amount' => 777000]);

    makeUserOverviewOrder($owner, Order::STATUS_CREATED);  // của owner — staff không thấy
    makeUserOverviewOrder($staff, Order::STATUS_CREATED);  // của staff — staff thấy

    Sanctum::actingAs($staff);

    $response = $this->getJson('/api/v1/user/overview?range=7d')->assertOk();

    $response
        ->assertJsonPath('result.can_view_finance', false)
        // [] = không có quyền, khác hẳn mảng zero-fill = có quyền nhưng chưa có dữ liệu.
        ->assertJsonPath('result.money_series', [])
        ->assertJsonCount(7, 'result.order_series');

    $series = $response->json('result.order_series');
    expect(array_sum(array_column($series, 'total')))->toBe(1);

    $byStatus = collect($response->json('result.order_status_breakdown'))->keyBy('status');
    expect($byStatus[Order::STATUS_CREATED]['count'])->toBe(1);
});

it('owner chưa có giao dịch vẫn nhận money_series đã lấp đầy 0', function () {
    Sanctum::actingAs(makeOverviewOwner());

    $series = $this->getJson('/api/v1/user/overview?range=7d')->assertOk()->json('result.money_series');

    expect($series)->toHaveCount(7);
    foreach ($series as $point) {
        // toEqual: JSON không giữ phần .0 của float nguyên nên 0.0 về thành int 0.
        expect($point['deposit'])->toEqual(0)
            ->and($point['spent'])->toEqual(0);
    }
});

it('money_series của owner khớp giao dịch deposit/withdraw đã completed', function () {
    $owner = makeOverviewOwner();
    Sanctum::actingAs($owner);

    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'deposit', 'status' => 'completed', 'amount' => 300000]);
    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'deposit', 'status' => 'completed', 'amount' => 200000]);
    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'withdraw', 'status' => 'completed', 'amount' => 120000]);
    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'deposit', 'status' => 'pending', 'amount' => 999000]);     // bỏ qua
    Transaction::query()->create(['user_id' => $owner->id, 'type' => 'adjustment', 'status' => 'completed', 'amount' => 555000]); // bỏ qua

    $series = $this->getJson('/api/v1/user/overview?range=7d')->assertOk()->json('result.money_series');
    $today = end($series);

    expect($today['bucket'])->toBe(now()->toDateString())
        ->and($today['deposit'])->toEqual(500000)
        ->and($today['spent'])->toEqual(120000);

    // Ngày trống trước đó vẫn được lấp 0.
    expect($series[0]['deposit'])->toEqual(0);
});

it('owner thấy chuỗi đơn của cả nhân viên trong nhóm', function () {
    $owner = makeOverviewOwner();
    $staff = makeOverviewStaff($owner);
    $outsider = makeOverviewOwner();

    makeUserOverviewOrder($owner, Order::STATUS_CREATED);
    makeUserOverviewOrder($staff, Order::STATUS_CREATED);
    makeUserOverviewOrder($outsider, Order::STATUS_CREATED); // người ngoài — không được lọt vào

    Sanctum::actingAs($owner);

    $series = $this->getJson('/api/v1/user/overview?range=7d')->assertOk()->json('result.order_series');

    expect(array_sum(array_column($series, 'total')))->toBe(2);
});
