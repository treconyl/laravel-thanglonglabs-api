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

/**
 * Chiết khấu lớn + phụ thu ảnh vượt = đơn không bao giờ vào sổ kế toán.
 *
 * Cơ chế hỏng: `line_total` gộp cả tiền hàng lẫn phụ thu ảnh vượt, nhưng khi đồng bộ thì
 * SyncOrderToAccountantJob TÁCH nó thành hai dòng — dòng sản phẩm (`line_total` trừ phụ thu)
 * và dòng `PHU_THU_ANH`. Nếu chiết khấu ăn quá tiền hàng, dòng sản phẩm ra số ÂM; kế toán
 * validate `items.*.line_total` với `min:0` nên trả 422, job release(30) ba lần rồi chết, và
 * đơn KHÔNG có SO, KHÔNG có HD — dấu vết duy nhất là một bản ghi trong `failed_jobs`.
 *
 * Hai chốt được kiểm ở đây:
 *  1. Nguồn — chiết khấu bị kẹp về đúng tiền hàng khi tính giá, nên `line_total` không bao
 *     giờ nhỏ hơn phần phụ thu nằm trong nó.
 *  2. Lúc đồng bộ — kể cả khi dữ liệu dòng hàng đã lệch sẵn dưới DB, payload vẫn không đẻ
 *     ra dòng âm và vẫn giữ BẤT BIẾN VÀNG sum(items[].line_total) === order.total_amount.
 */
const ACCOUNTANT_SYNC_URL = 'http://accountant.example.test/api/order-sync';

function discountTestUser(string $suffix = ''): User
{
    return User::forceCreate([
        'name' => 'Khách Chiết Khấu'.$suffix,
        'username' => 'kh-ck'.$suffix,
        'email' => 'kh-ck'.$suffix.'@example.com',
        'password' => bcrypt('password'),
    ]);
}

function fakeAccountantSync(): void
{
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', ACCOUNTANT_SYNC_URL);
    Config::set('services.accountant_sync.token', 'test-token');

    Http::fake([
        ACCOUNTANT_SYNC_URL => Http::response(['status' => true, 'message' => 'OK'], 200),
    ]);
}

/**
 * Rào chắn của chính kế toán, dựng lại y hệt `OrderSyncRequest::rules()` bên repo kế toán:
 * `items.*.line_total => ['required','numeric','min:0']`. Test phải fail vì đúng LÝ DO thật
 * (kế toán từ chối) chứ không chỉ vì một con số trông xấu.
 */
function assertAccountantWouldAcceptPayload(array $data): void
{
    foreach ($data['items'] as $index => $line) {
        expect($line['line_total'])->toBeGreaterThanOrEqual(
            0,
            "Dòng #{$index} ({$line['product_code']}) có line_total âm — kế toán sẽ trả 422 và đơn không lên sổ."
        );
        expect($line['unit_price'])->toBeGreaterThanOrEqual(0);
        expect($line['discount_amount'] ?? 0)->toBeGreaterThanOrEqual(0);
    }

    $linesTotal = array_sum(array_column($data['items'], 'line_total'));

    expect($linesTotal)->toBe(
        (int) $data['order']['total_amount'],
        'BẤT BIẾN VÀNG vỡ: tổng các dòng khác tổng đơn — sổ kế toán sẽ ghi sai số tiền.'
    );
}

/**
 * Đây là bảo đảm ĐANG thực sự giữ cho hệ thống an toàn hôm nay: chiết khấu mỗi bộ không bao
 * giờ vượt quá giá bộ. Nhờ nó mà `tiền hàng - chiết khấu >= 0`, và dòng sản phẩm gửi sang kế
 * toán không thể âm.
 *
 * Bảo đảm này nằm ở một class KHÁC hẳn chỗ tính `line_total`, và không có gì nhắc người sửa
 * rằng nới nó ra sẽ làm đơn im lặng biến mất khỏi sổ kế toán. Khoá lại tại đây để nếu ai đó
 * cho chiết khấu áp lên cả giá phụ kiện, hoặc bỏ `min()` trong `calculateDiscountAmount()`,
 * thì test đỏ ngay thay vì phát hiện qua một `failed_jobs` không ai đọc.
 */
it('không bao giờ trả về chiết khấu lớn hơn giá bộ, dù cấu hình chiết khấu to đến đâu', function (string $type, int $value) {
    $discount = new CustomerProductDiscount([
        'discount_type' => $type,
        'discount_value' => $value,
    ]);

    foreach ([0, 1, 50000, 100000, 999999] as $basePrice) {
        $perUnit = $discount->calculateDiscountAmount($basePrice);

        expect($perUnit)->toBeGreaterThanOrEqual(0)
            ->and($perUnit)->toBeLessThanOrEqual(
                $basePrice,
                "Chiết khấu {$perUnit} vượt giá bộ {$basePrice} — dòng sản phẩm gửi kế toán sẽ âm và đơn không lên sổ."
            );
    }
})->with([
    'giảm tiền mặt lớn hơn giá sản phẩm' => [CustomerProductDiscount::TYPE_FIXED, 500000],
    'giảm tiền mặt khổng lồ' => [CustomerProductDiscount::TYPE_FIXED, 99999999],
    'giảm 100%' => [CustomerProductDiscount::TYPE_PERCENT, 100],
    'giảm quá 100%' => [CustomerProductDiscount::TYPE_PERCENT, 250],
]);

it('không sinh dòng âm khi chiết khấu đã nuốt hết tiền hàng mà đơn vẫn có phụ thu ảnh vượt', function () {
    fakeAccountantSync();

    $user = discountTestUser('-a');

    // Tiền hàng 240.000 bị chiết khấu ăn sạch; chỉ còn 50.000 phụ thu ảnh vượt.
    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'CK-HET-HANG',
        'total_amount' => 50000,
        'status' => Order::STATUS_PRODUCED,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'ALBUM-20x30',
        'product_name' => 'Album 20x30',
        'quantity' => 2,
        'base_price' => 100000,
        'stand_price' => 20000,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 500000,
        'discount_amount' => 240000,
        'extra_quantity' => 5,
        'extra_image_price' => 10000,
        'line_total' => 50000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $data = $request->data();

        assertAccountantWouldAcceptPayload($data);

        // Dòng sản phẩm về 0 (chiết khấu ăn hết), phụ thu giữ nguyên 50.000.
        expect($data['items'][0]['line_total'])->toBe(0);
        expect($data['items'][1]['product_code'])->toBe('PHU_THU_ANH');
        expect($data['items'][1]['line_total'])->toBe(50000);

        return true;
    });

    expect($order->fresh()->accountant_synced_at)->not->toBeNull();
});

it('không sinh dòng âm khi phụ thu ảnh vượt lớn hơn cả tiền của dòng', function () {
    // Đây là ca hiểm nhất: `line_total` vẫn DƯƠNG nên mọi phép kiểm tra "line_total >= 0"
    // đều thấy sạch, nhưng phép trừ `line_total - phụ thu` vẫn ra âm.
    fakeAccountantSync();

    $user = discountTestUser('-b');

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'CK-LECH-DU-LIEU',
        'total_amount' => 30000,
        'status' => Order::STATUS_PRODUCED,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'ALBUM-25x35',
        'product_name' => 'Album 25x35',
        'quantity' => 1,
        'base_price' => 100000,
        'discount_amount' => 120000,
        'extra_quantity' => 5,
        'extra_image_price' => 10000, // phụ thu 50.000 > line_total 30.000
        'line_total' => 30000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $data = $request->data();

        assertAccountantWouldAcceptPayload($data);

        // Phụ thu bị kẹp về đúng số tiền thật của dòng; dòng sản phẩm về 0.
        expect($data['items'][0]['line_total'])->toBe(0);
        expect($data['items'][1]['product_code'])->toBe('PHU_THU_ANH');
        expect($data['items'][1]['line_total'])->toBe(30000);

        return true;
    });
});

it('kẹp theo ngân sách trên từng dòng phụ thu khi đơn có nhiều cỡ ảnh', function () {
    fakeAccountantSync();

    $user = discountTestUser('-c');

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'CK-NHIEU-CO',
        'total_amount' => 70000,
        'status' => Order::STATUS_PRODUCED,
        'accountant_synced_at' => null,
    ]);

    // Tổng phụ thu theo breakdown = 50.000 + 40.000 = 90.000 > line_total 70.000.
    // Nếu cứ bê nguyên cả hai dòng thì tổng chứng từ thành 90.000 (thừa 20.000) hoặc
    // dòng sản phẩm thành -20.000. Cả hai đều sai.
    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'BKTC-COMBO',
        'product_name' => 'Bộ khung tự chọn',
        'quantity' => 1,
        'base_price' => 200000,
        'discount_amount' => 200000,
        'line_total' => 70000,
        'display_size_breakdown' => [
            ['width_cm' => 20, 'height_cm' => 30, 'extra_quantity' => 5, 'extra_image_price' => 10000, 'extra_price_total' => 50000],
            ['width_cm' => 25, 'height_cm' => 35, 'extra_quantity' => 4, 'extra_image_price' => 10000, 'extra_price_total' => 40000],
        ],
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $data = $request->data();

        assertAccountantWouldAcceptPayload($data);

        // Dòng cỡ đầu ăn hết 50.000, dòng thứ hai chỉ còn 20.000 ngân sách.
        expect($data['items'][0]['line_total'])->toBe(0);
        expect($data['items'][1]['line_total'])->toBe(50000);
        expect($data['items'][2]['line_total'])->toBe(20000);

        return true;
    });
});

it('giữ nguyên cách tách dòng cho đơn bình thường (không chiết khấu)', function () {
    // Chốt chống hồi quy: bản vá chỉ được đụng vào ca bệnh lý, đơn thường phải y như cũ.
    fakeAccountantSync();

    $user = discountTestUser('-d');

    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'DON-BINH-THUONG',
        'total_amount' => 170000,
        'status' => Order::STATUS_PRODUCED,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'ANH-A4',
        'product_name' => 'Ảnh A4',
        'quantity' => 1,
        'base_price' => 100000,
        'stand_price' => 20000,
        'line_total' => 170000,
        'extra_quantity' => 5,
        'extra_image_price' => 10000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $data = $request->data();

        assertAccountantWouldAcceptPayload($data);

        expect($data['items'][0]['line_total'])->toBe(120000);
        expect($data['items'][1]['line_total'])->toBe(50000);

        return true;
    });
});

it('giữ bất biến vàng khi đơn vừa có chiết khấu nuốt hết tiền hàng vừa có phụ phí đơn gấp', function () {
    fakeAccountantSync();

    $user = discountTestUser('-e');

    // 50.000 phụ thu + 5.000 phụ phí gấp (10% của 50.000 tiền hàng còn lại).
    $order = Order::forceCreate([
        'user_id' => $user->id,
        'code' => 'CK-VA-GAP',
        'total_amount' => 55000,
        'status' => Order::STATUS_PRODUCED,
        'rush' => true,
        'rush_surcharge' => 5000,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'ALBUM-20x30',
        'product_name' => 'Album 20x30',
        'quantity' => 1,
        'base_price' => 100000,
        'discount_amount' => 100000,
        'extra_quantity' => 5,
        'extra_image_price' => 10000,
        'line_total' => 50000,
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $data = $request->data();

        assertAccountantWouldAcceptPayload($data);

        expect($data['items'][0]['line_total'])->toBe(0);
        expect($data['items'][1]['line_total'])->toBe(50000);
        expect($data['items'][2]['product_code'])->toBe('PHU_THU_GAP');
        expect($data['items'][2]['line_total'])->toBe(5000);

        return true;
    });
});
