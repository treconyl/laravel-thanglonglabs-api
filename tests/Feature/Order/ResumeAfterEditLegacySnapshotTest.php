<?php

use App\Jobs\PrintOrderReceiptJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::fake();
    Bus::fake();
});

it('sửa đơn với snapshot cũ (không có items_snapshot) vẫn in phiếu SỬA ĐƠN khi có ảnh mới', function () {
    $customer = User::query()->create([
        'name' => 'Khach',
        'username' => 'rael-customer',
        'email' => 'rael@example.test',
        'phone' => '0900000001',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'email_verified_at' => now(),
    ]);

    $order = Order::forceCreate([
        'user_id' => $customer->id,
        'code' => 'RAEL000001',
        'status' => Order::STATUS_PRINTING,
        'total_amount' => 100000,
        'ai_dispatched_at' => now(),
    ]);
    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_code' => 'RAEL1',
        'product_name' => 'San pham',
        'base_price' => 1000,
        'quantity' => 1,
        'line_total' => 1000,
        'images' => ['https://example.test/storage/a.jpg'],
    ]);

    $dir = storage_path('app/order_pause_snapshots');
    @mkdir($dir, 0777, true);
    $file = "{$dir}/RAEL000001.json";
    file_put_contents($file, json_encode(['images' => []]));

    Sanctum::actingAs($customer);
    $this->postJson("/api/v1/user/orders/{$order->id}/resume-after-edit")->assertOk();

    Bus::assertDispatched(PrintOrderReceiptJob::class, fn ($job) => $job->scanType === 'order_edited');
    @unlink($file);
});
