<?php

use App\Jobs\SyncOrderToAccountantJob;
use App\Models\CustomerProductDiscount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const SYNC_ENDPOINT = 'http://accountant.example.test/api/order-sync';

beforeEach(function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', SYNC_ENDPOINT);
    Config::set('services.accountant_sync.token', 'test-token');

    Http::fake([
        SYNC_ENDPOINT => Http::response([
            'status' => true,
            'message' => 'Success',
        ], 200),
    ]);
});

/**
 * Người dùng dùng chung cho mọi test — sync lấy parentAccount hoặc chính user.
 */
function syncTestUser(string $suffix): User
{
    return User::forceCreate([
        'name' => 'Khách '.$suffix,
        'username' => 'kh'.$suffix,
        'email' => "kh{$suffix}@example.com",
        'password' => bcrypt('password'),
    ]);
}

/**
 * Bắt payload thật mà job đã POST lên kế toán.
 *
 * @return array<string, mixed>
 */
function capturedPayload(): array
{
    $payload = [];

    Http::assertSent(function ($request) use (&$payload) {
        $payload = $request->data();

        return true;
    });

    return $payload;
}

it('gửi price_lining đúng dòng có lót album', function () {
    $user = syncTestUser('lining');

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SOLINING1',
        'total_amount' => 845000,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'AB2535-15T',
        'product_name' => 'Album 25x35 15 tờ',
        'quantity' => 1,
        'base_price' => 795000,
        'album_lining' => true,
        'lining_price' => 50000,
        // 1 × (795.000 + 50.000) = 845.000
        'line_total' => 845000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    $payload = capturedPayload();

    expect($payload['items'])->toHaveCount(1);
    expect($payload['items'][0]['price_lining'])->toBe(50000);
    expect($payload['items'][0]['line_total'])->toBe(845000);

    // Bất biến vàng
    expect(collect($payload['items'])->sum('line_total'))
        ->toBe($payload['order']['total_amount']);
});

it('thêm đúng 1 dòng PHU_THU_GAP khi đơn gấp bị thu phụ phí', function () {
    $user = syncTestUser('rush');

    // subtotal 1.000.000 + phụ phí 10% = 100.000 → tổng 1.100.000
    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SORUSH1',
        'total_amount' => 1100000,
        'rush' => true,
        'rush_surcharge' => 100000,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'IN1318',
        'product_name' => 'In 13x18',
        'quantity' => 1,
        'base_price' => 1000000,
        'line_total' => 1000000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    $payload = capturedPayload();

    $rushLines = collect($payload['items'])->where('product_code', 'PHU_THU_GAP')->values();

    expect($rushLines)->toHaveCount(1);
    expect($rushLines[0]['product_name'])->toBe('Phụ phí đơn gấp (10%)');
    expect($rushLines[0]['quantity'])->toBe(1);
    expect($rushLines[0]['unit_price'])->toBe(100000);
    expect($rushLines[0]['line_total'])->toBe(100000);
    expect($rushLines[0]['price_stand'])->toBe(0);
    expect($rushLines[0]['price_box'])->toBe(0);
    expect($rushLines[0]['price_lining'])->toBe(0);
    expect($rushLines[0]['notes'])->toContain('100.000');

    // Dòng phụ phí phải nằm SAU CÙNG
    expect(end($payload['items'])['product_code'])->toBe('PHU_THU_GAP');

    expect($payload['order']['rush'])->toBeTrue();
    expect($payload['order']['rush_surcharge'])->toBe(100000);

    // Bất biến vàng
    expect(collect($payload['items'])->sum('line_total'))
        ->toBe($payload['order']['total_amount']);
});

it('không thêm dòng PHU_THU_GAP khi đơn không gấp', function () {
    $user = syncTestUser('norush');

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SONORUSH1',
        'total_amount' => 500000,
        'rush' => false,
        'rush_surcharge' => 0,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'IN1318',
        'product_name' => 'In 13x18',
        'quantity' => 1,
        'base_price' => 500000,
        'line_total' => 500000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    $payload = capturedPayload();

    expect(collect($payload['items'])->pluck('product_code'))->not->toContain('PHU_THU_GAP');
    expect($payload['order']['rush'])->toBeFalse();
    expect($payload['order']['rush_surcharge'])->toBe(0);

    expect(collect($payload['items'])->sum('line_total'))
        ->toBe($payload['order']['total_amount']);
});

it('không thêm dòng PHU_THU_GAP khi đơn gấp còn trong hạn mức miễn phí', function () {
    $user = syncTestUser('rushfree');

    // rush = true nhưng chưa vượt quota → rush_surcharge = 0
    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SORUSHFREE1',
        'total_amount' => 500000,
        'rush' => true,
        'rush_surcharge' => 0,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'IN1318',
        'product_name' => 'In 13x18',
        'quantity' => 1,
        'base_price' => 500000,
        'line_total' => 500000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    $payload = capturedPayload();

    expect(collect($payload['items'])->pluck('product_code'))->not->toContain('PHU_THU_GAP');
    expect($payload['order']['rush'])->toBeTrue();
    expect($payload['order']['rush_surcharge'])->toBe(0);

    expect(collect($payload['items'])->sum('line_total'))
        ->toBe($payload['order']['total_amount']);
});

it('BẤT BIẾN VÀNG: sum(items[].line_total) === order.total_amount trên đơn đủ tính năng', function () {
    $user = syncTestUser('golden');

    // ---- Dòng 1: album có lót + chân đế + hộp, số lượng 2 ----
    // 2 × (600.000 + 30.000 chân + 150.000 hộp + 50.000 lót) = 1.660.000
    $line1 = 1660000;

    // ---- Dòng 2: có chiết khấu + phụ thu ảnh vượt cỡ ----
    // gốc 1 × 1.000.000 − chiết khấu 100.000 = 900.000
    // phụ thu ảnh vượt: 3 ảnh × 20.000 = 60.000
    // line_total (api đã gồm phụ thu) = 960.000
    $line2 = 960000;

    $subtotal = $line1 + $line2;                 // 2.620.000
    $rushSurcharge = (int) round($subtotal * Order::RUSH_SURCHARGE_RATE); // 262.000
    $orderTotal = $subtotal + $rushSurcharge;    // 2.882.000

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SOGOLDEN1',
        'total_amount' => $orderTotal,
        'rush' => true,
        'rush_surcharge' => $rushSurcharge,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'AB2535-15T',
        'product_name' => 'Album 25x35 15 tờ',
        'quantity' => 2,
        'base_price' => 600000,
        'has_stand' => true,
        'stand_price' => 30000,
        'album_box' => true,
        'box_price' => 150000,
        'album_lining' => true,
        'lining_price' => 50000,
        'line_total' => $line1,
        'images' => [],
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'IN6090',
        'product_name' => 'In 60x90',
        'quantity' => 1,
        'base_price' => 1000000,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 100000,
        'discount_amount' => 100000,
        'extra_quantity' => 3,
        'extra_image_price' => 20000,
        'line_total' => $line2,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    $payload = capturedPayload();

    $items = collect($payload['items']);

    // 2 dòng sản phẩm + 1 dòng phụ thu ảnh + 1 dòng phụ phí gấp
    expect($items)->toHaveCount(4);
    expect($items->pluck('product_code')->all())->toBe([
        'AB2535-15T',
        'IN6090',
        'PHU_THU_ANH',
        'PHU_THU_GAP',
    ]);

    // Lót album đi đúng dòng của nó, các dòng khác bằng 0
    expect($items[0]['price_lining'])->toBe(50000);
    expect($items[0]['price_stand'])->toBe(30000);
    expect($items[0]['price_box'])->toBe(150000);
    expect($items[1]['price_lining'])->toBe(0);
    expect($items[2]['price_lining'])->toBe(0);
    expect($items[3]['price_lining'])->toBe(0);

    // Chiết khấu vẫn đi kèm dòng của nó
    expect($items[1]['discount_amount'])->toBe(100000);

    // Phụ thu ảnh vượt tách ra khỏi dòng sản phẩm
    expect($items[1]['line_total'])->toBe($line2 - 60000);
    expect($items[2]['line_total'])->toBe(60000);

    // Phụ phí gấp
    expect($items[3]['line_total'])->toBe($rushSurcharge);

    // ================= BẤT BIẾN VÀNG =================
    expect($items->sum('line_total'))->toBe($orderTotal);
    expect($items->sum('line_total'))->toBe($payload['order']['total_amount']);
    // =================================================
});
