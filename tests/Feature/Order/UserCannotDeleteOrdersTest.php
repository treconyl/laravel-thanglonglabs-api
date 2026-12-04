<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Regression: `GET /v1/user/orders?ids=1,2&action=delete` từng rơi vào
 * `Controller::action()` → `whereIn('id', $ids)->each->delete()`.
 *
 * Hai chỗ chết người: bảng `orders` KHÔNG có soft-delete (xoá là mất hẳn), và
 * `action()` KHÔNG lọc theo chủ sở hữu → bất kỳ khách nào đăng nhập cũng xoá
 * được đơn của MỌI cửa hàng khác, chỉ bằng một request GET.
 */
function createDeleteProbeUser(string $suffix): User
{
    return User::query()->create([
        'name' => 'Delete Probe '.$suffix,
        'username' => 'delete-probe-'.$suffix,
        'email' => 'delete-probe-'.$suffix.'@example.com',
        'phone' => '09096'.str_pad($suffix, 5, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

function createProbeOrder(User $owner): Order
{
    return Order::query()->create([
        'code' => 'OD'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
        'total_amount' => 250000,
    ]);
}

it('does not delete the customer own order through the ids+action query', function () {
    $owner = createDeleteProbeUser('1');
    $order = createProbeOrder($owner);

    Sanctum::actingAs($owner);

    test()->getJson('/api/v1/user/orders?ids='.$order->id.'&action=delete')->assertOk();

    $this->assertDatabaseHas('orders', ['id' => $order->id]);
});

it('does not let one customer wipe another shop orders', function () {
    $victim = createDeleteProbeUser('2');
    $attacker = createDeleteProbeUser('3');

    $victimOrders = [createProbeOrder($victim), createProbeOrder($victim)];

    Sanctum::actingAs($attacker);

    $ids = implode(',', array_map(fn (Order $o) => $o->id, $victimOrders));
    test()->getJson('/api/v1/user/orders?ids='.$ids.'&action=delete')->assertOk();

    foreach ($victimOrders as $order) {
        $this->assertDatabaseHas('orders', ['id' => $order->id]);
    }
});

it('still returns the order list when ids is present', function () {
    // Bỏ nhánh action() không được làm hỏng endpoint danh sách.
    $owner = createDeleteProbeUser('4');
    createProbeOrder($owner);

    Sanctum::actingAs($owner);

    test()->getJson('/api/v1/user/orders?ids=999999&action=delete')
        ->assertOk()
        ->assertJsonStructure(['data']);
});
