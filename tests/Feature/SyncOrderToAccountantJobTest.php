<?php

use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

it('builds the correct payload and syncs order to accountant', function () {
    // Enable the sync configuration
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');

    $user = User::forceCreate([
        'name' => 'Test User',
        'username' => 'testuser',
        'email' => 'test@example.com',
        'password' => bcrypt('password'),
    ]);

    // Create a mock order with items
    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SO12345',
        'total_amount' => 150000,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
    ]);

    $item = OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_name' => 'Ảnh A4',
        'quantity' => 1,
        'base_price' => 100000,
        'line_total' => 150000,
        'stand_price' => 20000,
        'box_price' => 30000,
        'extra_quantity' => 2,
        'extra_image_price' => 10000,
        'images' => [],
    ]);

    // Mock HTTP request
    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response([
            'status' => true,
            'message' => 'Success',
        ], 200),
    ]);

    // Dispatch the job
    (new SyncOrderToAccountantJob($order->id))->handle();

    // Assert it was synced
    expect($order->fresh()->accountant_synced_at)->not->toBeNull();

    // Assert the exact payload sent
    Http::assertSent(function ($request) {
        $data = $request->data();

        return $data['order']['code'] === 'SO12345' &&
               $data['items'][0]['product_name'] === 'Ảnh A4' &&
               $data['items'][0]['price_stand'] === 20000 &&
               $data['items'][0]['price_box'] === 30000 &&
               count($data['items']) === 2 &&
               $data['items'][1]['product_code'] === 'PHU_THU_ANH' &&
               $data['items'][1]['quantity'] === 2 &&
               $data['items'][1]['unit_price'] === 10000 &&
               str_contains($data['items'][1]['notes'], 'Phụ thu 2 bản');
    });
});

it('does not sync the item folder name into accountant notes', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');

    $user = User::forceCreate([
        'name' => 'Test User',
        'username' => 'testuser2',
        'email' => 'test2@example.com',
        'password' => bcrypt('password'),
    ]);

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SO54321',
        'total_amount' => 100000,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
    ]);

    // Dòng in thường: folder name (notes) chỉ lặp lại tên SP, không có ghi chú in thật.
    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'IN1318PLAS',
        'product_name' => '13x18 ép plastic',
        'quantity' => 1,
        'base_price' => 100000,
        'line_total' => 100000,
        'notes' => '13x18 ep plastic',
        'print_note' => null,
        'images' => [],
    ]);

    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response([
            'status' => true,
            'message' => 'Success',
        ], 200),
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $data = $request->data();

        return count($data['items']) === 1 &&
               $data['items'][0]['product_code'] === 'IN1318PLAS' &&
               $data['items'][0]['notes'] === null;
    });
});

/**
 * Payload chở TÊN IN RA của dòng bộ khung tự chọn — cùng chuỗi hoá đơn PDF của khách.
 *
 * Trước 10/09/2026 phần mềm kế toán tự DỰNG LẠI tên này bằng cách đọc ngược tên kỹ thuật
 * cộng các dòng `PHU_THU_ANH` (`SalesInvoicePrintLines::describeFrameSet()`). Cách đó đúng
 * 15/16 bộ trên sổ thật và KHÔNG BAO GIỜ đúng với bộ ăn combo riêng của khách: combo trả
 * giá trọn gói nên không phát dòng phụ thu nào, số ảnh từng cỡ chỉ còn nằm trong
 * `display_size_breakdown` — dữ liệu chưa bao giờ được gửi sang.
 *
 * Mặt hàng thường phải gửi `null`: đè tên ghi sổ của kế toán (họ hay sửa tay ô đó) bằng
 * tên máy sinh là hỏng danh mục hàng loạt mà không ai soi ra.
 */
it('gửi tên in ra của bộ khung tự chọn sang kế toán, mặt hàng khác thì không', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');

    $user = User::forceCreate([
        'name' => 'Khách BKTC',
        'username' => 'khach-bktc-sync',
        'email' => 'khach-bktc-sync@example.com',
        'password' => bcrypt('password'),
    ]);

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SO-BKTC-SYNC',
        'total_amount' => 550000,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
    ]);

    // Bộ ăn combo: 2 bộ × 250.000, phụ thu đã san phẳng về 0 nên KHÔNG có dòng PHU_THU_ANH.
    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'BKTC1318SANNK1',
        'product_name' => 'Bộ khung tự chọn: BKTC1318SANNK1 (13x18), BKTC1521SANNK1 (15x21)',
        'quantity' => 2,
        'base_price' => 250000,
        'line_total' => 500000,
        'frame_combo_code' => 'TKT-01',
        'display_size_breakdown' => [
            ['width_cm' => 13, 'height_cm' => 18, 'included_quantity' => 7, 'included_total' => 14, 'extra_quantity' => 0, 'extra_price_total' => 0],
            ['width_cm' => 15, 'height_cm' => 21, 'included_quantity' => 2, 'included_total' => 4, 'extra_quantity' => 0, 'extra_price_total' => 0],
        ],
        'images' => [],
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'AP60904KVB',
        'product_name' => 'Ảnh phóng 60x90',
        'quantity' => 1,
        'base_price' => 50000,
        'line_total' => 50000,
        'images' => [],
    ]);

    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response(['status' => true, 'message' => 'Success'], 200),
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $items = $request->data()['items'];

        return $items[0]['display_name'] === 'BKTC 7a 13x18 - 2a 15x21 (TKT-01)'
            // Tên GHI SỔ giữ nguyên — hai tên hai vai, không đè lẫn nhau.
            && $items[0]['product_name'] === 'Bộ khung tự chọn: BKTC1318SANNK1 (13x18), BKTC1521SANNK1 (15x21)'
            && $items[1]['display_name'] === null
            && count($items) === 2;
    });
});

it('sends couple_name straight from the order column', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');

    $user = User::forceCreate([
        'name' => 'Test User',
        'username' => 'testuser-couple-1',
        'email' => 'couple1@example.com',
        'password' => bcrypt('password'),
    ]);

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SO-COUPLE-1',
        'total_amount' => 50000,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
        'couple_name' => 'QUYỀN - PHƯƠNG',
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_name' => 'Ảnh phóng 60x90',
        'quantity' => 1,
        'base_price' => 50000,
        'line_total' => 50000,
        'images' => [],
    ]);

    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response(['status' => true, 'message' => 'Success'], 200),
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(fn ($request) => $request->data()['order']['couple_name'] === 'QUYỀN - PHƯƠNG');
});

it('falls back to groom/bride names when couple_name is blank', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');

    $user = User::forceCreate([
        'name' => 'Test User',
        'username' => 'testuser-couple-2',
        'email' => 'couple2@example.com',
        'password' => bcrypt('password'),
    ]);

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SO-COUPLE-2',
        'total_amount' => 50000,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
        'couple_name' => null,
        'groom_name' => 'Quyền',
        'bride_name' => 'Phương',
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_name' => 'Ảnh phóng 60x90',
        'quantity' => 1,
        'base_price' => 50000,
        'line_total' => 50000,
        'images' => [],
    ]);

    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response(['status' => true, 'message' => 'Success'], 200),
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(fn ($request) => $request->data()['order']['couple_name'] === 'Quyền & Phương');
});

it('sends null couple_name when order has neither field filled', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');

    $user = User::forceCreate([
        'name' => 'Test User',
        'username' => 'testuser-couple-3',
        'email' => 'couple3@example.com',
        'password' => bcrypt('password'),
    ]);

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'SO-COUPLE-3',
        'total_amount' => 50000,
        'accountant_synced_at' => null,
        'status' => Order::STATUS_PRODUCED,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_name' => 'Ảnh phóng 60x90',
        'quantity' => 1,
        'base_price' => 50000,
        'line_total' => 50000,
        'images' => [],
    ]);

    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response(['status' => true, 'message' => 'Success'], 200),
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(fn ($request) => $request->data()['order']['couple_name'] === null);
});
