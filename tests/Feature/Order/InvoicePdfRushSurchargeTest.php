<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Hoá đơn PDF khách tải về (`GET /v1/user/orders/{id}/invoice`) phải GIẢI THÍCH
 * được khoản chênh giữa "Cộng tiền hàng" (Σ line_total của bảng hàng hoá) và
 * "Tổng cộng" (`orders.total_amount`).
 *
 * Phụ phí đơn gấp 10% nằm trong `total_amount` nhưng không có dòng nào trong
 * bảng hàng hoá → trước bản vá này khách nhìn hoá đơn thấy thừa tiền không rõ
 * từ đâu.
 *
 * ---
 * VÌ SAO KHẲNG ĐỊNH TRÊN HTML CHỨ KHÔNG PHẢI BYTE PDF:
 * dompdf nén nội dung text vào stream FlateDecode, moi chữ ra khỏi byte PDF vừa
 * chậm vừa giòn (phụ thuộc font subsetting). Nên test đi ĐÚNG đường production
 * — gọi thật endpoint, để controller tự dựng dữ liệu — nhưng bắt lại data mà
 * controller truyền xuống view (qua `View::composer`) rồi render CHÍNH blade đó
 * ra HTML để soi. Cách này vẫn bắt được cả hai lỗi thật:
 *   1. controller quên truyền `$rushSurcharge`,
 *   2. blade quên/in sai dòng phụ phí.
 * Song song đó vẫn assert response là PDF 200 để chắc dompdf không nổ.
 */
const INVOICE_RUSH_VIEW = 'invoices.sales-invoice';

function createRushInvoiceOwner(string $suffix): User
{
    $user = User::query()->create([
        'name' => 'Rush Invoice Owner'.$suffix,
        'username' => 'rush-invoice'.$suffix,
        'email' => 'rush-invoice'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0916000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    return $user->fresh();
}

/**
 * Dựng đơn ở đúng trạng thái dữ liệu cần kiểm tra (kể cả trạng thái "lệch" của
 * đơn cũ), thay vì đi qua luồng tạo đơn — ở đây đang test tầng in hoá đơn.
 *
 * @param  array<int, int>  $lineTotals
 */
function createRushInvoiceOrder(User $owner, array $lineTotals, int $rushSurcharge, int $totalAmount): Order
{
    $order = Order::query()->create([
        'code' => 'OD'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => Order::STATUS_PRODUCED,
        'total_amount' => $totalAmount,
        'rush' => $rushSurcharge > 0,
        'rush_surcharge' => $rushSurcharge,
    ]);

    foreach ($lineTotals as $index => $lineTotal) {
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_code' => 'RUSHINV'.($index + 1),
            'product_name' => 'San pham test '.($index + 1),
            'base_price' => $lineTotal,
            'quantity' => 1,
            'line_total' => $lineTotal,
        ]);
    }

    return $order->fresh();
}

/**
 * Gọi endpoint thật, trả về [HTML của hoá đơn, data view, response].
 *
 * @return array{0: string, 1: array<string, mixed>, 2: TestResponse}
 */
function renderInvoiceHtmlFor(Order $order): array
{
    $captured = [];

    View::composer(INVOICE_RUSH_VIEW, function ($view) use (&$captured) {
        $captured = $view->getData();
    });

    $response = test()->get('/api/v1/user/orders/'.$order->id.'/invoice');

    expect($captured)->not->toBeEmpty('Controller không render view hoá đơn.');

    // Render lại CHÍNH blade đó bằng ĐÚNG data controller đã truyền.
    $html = View::make(INVOICE_RUSH_VIEW, $captured)->render();

    return [$html, $captured, $response];
}

it('in dòng phụ phí đơn gấp với đúng số tiền, và tiền hàng + phụ phí = tổng cộng', function () {
    // 296.665 tiền hàng → phụ phí round(29.666,5) = 29.667 → tổng 326.332.
    // Chọn số lẻ để bắt lỗi làm tròn, không phải số chia hết ngẫu nhiên.
    $owner = createRushInvoiceOwner('-rush');
    $order = createRushInvoiceOrder($owner, [250000, 46665], 29667, 326332);

    Sanctum::actingAs($owner);

    [$html, $data, $response] = renderInvoiceHtmlFor($order);

    // dompdf vẫn phải dựng được file thật.
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');

    expect($data['subtotal'])->toBe(296665)
        ->and($data['rushSurcharge'])->toBe(29667)
        ->and($data['total'])->toBe(326332);

    // Dòng phụ phí có mặt, đúng nhãn và đúng số tiền định dạng như các dòng khác.
    expect($html)->toContain('Phụ phí đơn gấp (10%)')
        ->and($html)->toContain('29.667');

    // Ba con số trên bảng tổng kết phải tự cộng đúng — đây là thứ khách kiểm tra.
    expect($html)->toContain('296.665')
        ->and($html)->toContain('326.332');
    expect($data['subtotal'] + $data['rushSurcharge'])->toBe($data['total']);

    // Và đúng thứ tự kế toán: sau "Cộng tiền hàng", trước "Tổng cộng".
    expect(mb_strpos($html, 'Cộng tiền hàng'))
        ->toBeLessThan(mb_strpos($html, 'Phụ phí đơn gấp (10%)'));
    expect(mb_strpos($html, 'Phụ phí đơn gấp (10%)'))
        ->toBeLessThan(mb_strpos($html, 'Tổng cộng tiền hàng'));
});

it('không in dòng phụ phí trên đơn không gấp', function () {
    $owner = createRushInvoiceOwner('-normal');
    $order = createRushInvoiceOrder($owner, [250000, 46665], 0, 296665);

    Sanctum::actingAs($owner);

    [$html, $data, $response] = renderInvoiceHtmlFor($order);

    $response->assertOk();

    expect($data['rushSurcharge'])->toBe(0)
        ->and($data['subtotal'])->toBe(296665)
        ->and($data['total'])->toBe(296665);

    expect($html)->not->toContain('Phụ phí đơn gấp');
});

it('không in dòng phụ phí khi nó KHÔNG khớp phần chênh (đơn cũ lệch dữ liệu)', function () {
    // Đơn bị sửa items trước bản vá `updateItems()`: `total_amount` rơi mất phụ
    // phí nhưng cột `rush_surcharge` vẫn giữ số cũ. In ra sẽ là hoá đơn cộng sai
    // (296.665 + 25.000 = 296.665) — thà không in.
    $owner = createRushInvoiceOwner('-legacy');
    $order = createRushInvoiceOrder($owner, [250000, 46665], 25000, 296665);

    Sanctum::actingAs($owner);

    [$html, $data, $response] = renderInvoiceHtmlFor($order);

    $response->assertOk();

    expect((int) $order->rush_surcharge)->toBe(25000)
        ->and($data['rushSurcharge'])->toBe(0);

    expect($html)->not->toContain('Phụ phí đơn gấp');
});
