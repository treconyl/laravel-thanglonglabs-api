<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function auditOrderFor(string $code): Order
{
    $owner = User::query()->create([
        'name' => 'Khach audit',
        'username' => 'audit-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0918000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    return Order::query()->create([
        'code' => $code,
        'user_id' => $owner->id,
        'status' => Order::STATUS_DELIVERED,
        'sort_order' => 1,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'customer_name' => $owner->name,
        'customer_phone' => $owner->phone,
        'shop_name' => 'Shop Audit',
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901111111',
        'delivery_address' => '123 Test Street',
        'rush' => false,
        'color_test' => false,
        'split_delivery' => false,
    ]);
}

/**
 * @param  array<int, string>  $images
 */
function auditItemFor(Order $order, array $images): OrderItem
{
    return OrderItem::query()->create([
        'order_id' => $order->id,
        'product_name' => 'San pham audit',
        'width_cm' => 20,
        'height_cm' => 30,
        'quantity' => 1,
        'base_price' => 0,
        'line_total' => 0,
        'images' => $images,
    ]);
}

it('bao loi khi order_item tro vao thu muc nhap cua khach', function () {
    Storage::fake('public');

    $order = auditOrderFor('2600LC');
    auditItemFor($order, ['/storage/HOÀNG KIM HD/orders/August2026/20/1_preview.webp']);

    $this->artisan('orders:audit-image-paths')
        ->expectsOutputToContain('1 anh dang tro ra ngoai thu muc don chuan.')
        ->assertExitCode(1);
});

it('im lang khi moi anh deu nam trong thu muc don chuan', function () {
    Storage::fake('public');

    $order = auditOrderFor('2600ZT');
    auditItemFor($order, ['/storage/August2026/31/MIMOSA/2600ZT/2600ZT-04/20x30_trang_002_preview.webp']);

    $this->artisan('orders:audit-image-paths')
        ->expectsOutputToContain('Khong co anh nao tro ra ngoai thu muc don chuan.')
        ->assertExitCode(0);
});

it('soi ca cot original_images chu khong chi images', function () {
    Storage::fake('public');

    $order = auditOrderFor('2600QD');
    $item = auditItemFor($order, ['/storage/August2026/25/KEN/2600QD/2600QD-01/20x30_trang_001_preview.webp']);
    $item->forceFill(['original_images' => ['KÉN/orders/August2026/25/ken02001.jpg']])->save();

    $this->artisan('orders:audit-image-paths')
        ->expectsOutputToContain('1 anh dang tro ra ngoai thu muc don chuan.')
        ->assertExitCode(1);
});

it('bao duoc file con hay mat khi bat --check-files', function () {
    Storage::fake('public');

    $alive = 'MIMOSA/orders/August2026/31/con_song.jpg';
    Storage::disk('public')->put($alive, 'x');

    $order = auditOrderFor('2600WK');
    auditItemFor($order, ['/storage/'.$alive, '/storage/MIMOSA/orders/August2026/29/da_mat.jpg']);

    $exitCode = Artisan::call('orders:audit-image-paths', ['--check-files' => true, '--json' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('"file": "CON"')
        ->and($output)->toContain('"file": "MAT"')
        ->and($output)->toContain('con_song.jpg')
        ->and($output)->toContain('da_mat.jpg');
});
