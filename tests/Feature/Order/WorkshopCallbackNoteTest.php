<?php

use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const WORKSHOP_TEST_TOKEN = 'workshop-test-token';

beforeEach(function () {
    config(['services.workshop.callback_token' => WORKSHOP_TEST_TOKEN]);
});

function workshopCallback(array $payload): TestResponse
{
    return test()->withHeader('X-WORKSHOP-TOKEN', WORKSHOP_TEST_TOKEN)
        ->postJson('/api/workshop/callback', $payload);
}

function createWorkshopOrderOwner(): User
{
    return User::query()->create([
        'name' => 'Chủ đơn Workshop',
        'username' => 'workshop-owner',
        'email' => 'workshop-owner@example.com',
        'phone' => '0903333444',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'email_verified_at' => now(),
    ]);
}

function createWorkshopOrder(): Order
{
    // Đuôi mã đơn chạy theo BỘ ĐẾM chứ không random: `mt_rand()` chỉ cho 4 ký tự hex,
    // mà `ymdHis` thì cả test dựng nhiều đơn đều rơi vào CÙNG một giây ⇒ chỗ duy nhất
    // chống trùng UNIQUE `orders.code` là 4 ký tự đó. Bộ đếm thì trùng là không thể.
    static $seq = 0;
    $seq++;

    $owner = createWorkshopOrderOwner();

    return Order::query()->create([
        'code' => 'OD'.now()->format('ymdHis').str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
        'sort_order' => 1,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'customer_name' => $owner->name,
        'customer_phone' => $owner->phone,
        'shop_name' => 'Shop Test',
        'delivery_name' => 'Khách giao hàng',
        'delivery_phone' => '0901111111',
        'delivery_address' => '123 Test Street',
        'rush' => false,
        'color_test' => false,
        'split_delivery' => false,
        'accountant_synced_at' => now(),
    ]);
}

it('ghi note tiếng Việt chuẩn, không rò message tiếng Anh và số liệu kỹ thuật của Workshop', function () {
    $order = createWorkshopOrder();

    // Payload đúng như Workshop gửi thật (xem ảnh timeline khách báo lỗi).
    workshopCallback([
        'order_code' => $order->code,
        'status' => 'success',
        'processed' => 16,
        'failed' => 0,
        'message' => 'AI Upscaling completed. Paused for color correction.',
    ])->assertOk();

    $note = OrderStatusLog::query()
        ->where('order_id', $order->id)
        ->where('status', Order::STATUS_PRINTING)
        ->value('note');

    expect($note)->toBe(Order::getStatusNote(Order::STATUS_PRINTING))
        ->and($note)->not->toContain('processed=')
        ->and($note)->not->toContain('failed=')
        ->and($note)->not->toContain('AI Upscaling');
});

it('ghi lý do thất bại bằng tiếng Việt thay vì message thô của Workshop', function () {
    $order = createWorkshopOrder();

    workshopCallback([
        'order_code' => $order->code,
        'status' => 'failed',
        'message' => 'CUDA out of memory on worker gpu-03',
    ])->assertOk();

    $order->refresh();

    expect($order->fail_reason)->toBe('Workshop xử lý ảnh thất bại.')
        ->and($order->fail_reason)->not->toContain('CUDA');
});
