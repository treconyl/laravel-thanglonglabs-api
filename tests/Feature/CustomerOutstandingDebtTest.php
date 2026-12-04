<?php

use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Cột "Công nợ" ở danh sách khách hàng admin.
 *
 * Công nợ = tổng `total_amount` đơn chưa `payment_confirmed`, bỏ đơn huỷ/thất bại,
 * GỘP đơn của chủ shop + toàn bộ nhân viên (vì `orders.user_id` ghi người ĐẶT).
 */
function createDebtCustomer(string $suffix, ?int $parentId = null): User
{
    return User::query()->create([
        'name' => 'Debt Customer '.$suffix,
        'username' => 'debt-customer-'.$suffix,
        'email' => 'debt-'.$suffix.'@example.com',
        'phone' => '09081'.str_pad($suffix, 5, '0', STR_PAD_LEFT),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
        'parent_user_id' => $parentId,
    ])->fresh();
}

function createDebtOrder(User $user, int $amount, bool $paymentConfirmed = false, string $status = Order::STATUS_DELIVERED): Order
{
    return Order::forceCreate([
        'code' => 'OD'.substr(md5($user->id.$amount.$status.uniqid()), 0, 8),
        'user_id' => $user->id,
        'status' => $status,
        'payment_confirmed' => $paymentConfirmed,
        'total_amount' => $amount,
    ]);
}

function fetchCustomerRow(int $userId): ?array
{
    $response = test()->getJson('/api/v1/admin/customer?per_page=100');
    $response->assertOk();

    foreach ($response->json('data') ?? [] as $row) {
        if ((int) ($row['id'] ?? 0) === $userId) {
            return $row;
        }
    }

    return null;
}

/** Cột công nợ chỉ trả cho admin / super-admin (`CustomerController::canViewCustomerDebt`). */
function actAsDebtAdmin(bool $withAdminRole = true): void
{
    $admin = User::query()->create([
        'name' => 'Debt Admin',
        'username' => 'debt-admin',
        'email' => 'debt-admin@example.com',
        'phone' => '0908999888',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);

    if ($withAdminRole) {
        $role = Role::query()->firstOrCreate(['name' => User::ROLE_ADMIN], ['description' => 'Admin']);
        $admin->roles()->attach($role->id);
    }

    Sanctum::actingAs($admin->fresh());
}

it('rolls a shop staff debt up into the owner row', function () {
    actAsDebtAdmin();

    $owner = createDebtCustomer('1');
    $staff = createDebtCustomer('2', $owner->id);

    createDebtOrder($owner, 300000);
    createDebtOrder($staff, 200000);

    expect(fetchCustomerRow($owner->id)['outstanding_debt'])->toBe(500000);
});

it('leaves the staff row empty so the debt is not counted twice', function () {
    actAsDebtAdmin();

    $owner = createDebtCustomer('3');
    $staff = createDebtCustomer('4', $owner->id);

    createDebtOrder($staff, 200000);

    expect(fetchCustomerRow($staff->id)['outstanding_debt'])->toBeNull();
    expect(fetchCustomerRow($owner->id)['outstanding_debt'])->toBe(200000);
});

it('ignores paid orders and cancelled ones', function () {
    actAsDebtAdmin();

    $owner = createDebtCustomer('5');

    createDebtOrder($owner, 100000);                                            // tính
    createDebtOrder($owner, 900000, true);                                    // đã trả
    createDebtOrder($owner, 700000, false, Order::STATUS_CANCELLED);         // đơn huỷ

    expect(fetchCustomerRow($owner->id)['outstanding_debt'])->toBe(100000);
});

it('reports zero for a customer with nothing outstanding', function () {
    actAsDebtAdmin();

    $owner = createDebtCustomer('6');

    expect(fetchCustomerRow($owner->id)['outstanding_debt'])->toBe(0);
});

it('hides the debt column from staff without an admin role', function () {
    actAsDebtAdmin(withAdminRole: false);

    $owner = createDebtCustomer('7');
    createDebtOrder($owner, 100000);

    expect(fetchCustomerRow($owner->id)['outstanding_debt'])->toBeNull();
});
