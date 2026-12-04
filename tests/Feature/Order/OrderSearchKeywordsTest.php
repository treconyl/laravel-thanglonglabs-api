<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

/**
 * Ô tìm kiếm danh sách đơn: trước đây chỉ quét mã đơn + tên/SĐT người NHẬN hàng,
 * nên gõ tên cửa hàng ra 0 kết quả mà không có dấu hiệu nào cho thấy là do bộ lọc.
 */
function createSearchableOrder(string $code, string $shopName, string $customerName, string $customerPhone): Order
{
    Bus::fake();

    $owner = User::query()->create([
        'name' => $customerName,
        'username' => 'search-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => $customerPhone,
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'email_verified_at' => now(),
    ]);

    return Order::query()->create([
        'code' => $code,
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
        'sort_order' => 1,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'customer_name' => $customerName,
        'customer_phone' => $customerPhone,
        'shop_name' => $shopName,
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901111111',
        'delivery_address' => '123 Test Street',
        'rush' => false,
        'color_test' => false,
        'split_delivery' => false,
    ]);
}

beforeEach(function () {
    createSearchableOrder('2600LC', 'SHOP KIM HD', 'Anh Kim', '0900000001');
    createSearchableOrder('2600LF', 'SHOP VINH', 'Chi Vinh', '0900000002');
});

it('finds an order by shop name', function () {
    expect(Order::keywords('KIM HD')->pluck('code')->all())->toBe(['2600LC']);
});

it('finds an order by customer name and phone', function () {
    expect(Order::keywords('Chi Vinh')->pluck('code')->all())->toBe(['2600LF'])
        ->and(Order::keywords('0900000001')->pluck('code')->all())->toBe(['2600LC']);
});

it('still finds an order by code', function () {
    expect(Order::keywords('2600LF')->pluck('code')->all())->toBe(['2600LF']);
});

it('returns everything when no keyword is given', function () {
    expect(Order::keywords(null)->count())->toBe(2)
        ->and(Order::keywords('')->count())->toBe(2);
});
