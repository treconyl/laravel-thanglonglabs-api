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
 * Dòng "Chiết khấu khách hàng" ở khối tổng của hoá đơn PDF.
 *
 * Khách chốt 10/09/2026: **mặc định KHÔNG in** — cột "Đơn giá" vốn đã là giá sau giảm nên tờ
 * giấy đưa khách không cần nhắc lại. Muốn in kèm thì gọi `?show_discount=1`.
 *
 * 🚨 Bản khách TỰ TẢI trên web đi qua đúng endpoint này và không ai gắn tham số, nên đường
 * online luôn ẩn. Đó là lý do phép mặc-định-ẩn phải nằm ở đây chứ không phải ở giao diện.
 *
 * Tên hàm helper phải KHÁC mọi file test khác cùng thư mục: Pest nạp mọi file trong một
 * process nên trùng tên hàm là fatal error.
 */
const INVOICE_DISCOUNT_ROW_VIEW = 'invoices.sales-invoice';

function createDiscountRowOwner(): User
{
    return User::query()->create([
        'name' => 'Invoice Discount Owner',
        'username' => 'invoice-discount-row',
        'email' => 'invoice-discount-row@example.com',
        'phone' => fake()->unique()->numerify('0918000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

/** Đơn một dòng: gốc 275.000 × 2 ảnh, giảm 25.000/ảnh ⇒ thu 500.000 (đúng shape đơn 2601FO). */
function createDiscountRowOrder(User $owner): Order
{
    $order = Order::query()->create([
        'code' => 'ODCK'.substr(md5(uniqid()), 0, 6),
        'user_id' => $owner->id,
        'status' => Order::STATUS_IN_PRODUCTION,
        'total_amount' => 500000,
        'rush' => false,
        'rush_surcharge' => 0,
    ]);

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_code' => 'AP60904KAL5V',
        'product_name' => '60x90 4K AL5V - 60x90',
        'base_price' => 275000,
        'quantity' => 1,
        'included_quantity' => 1,
        'uploaded_quantity' => 2,
        'extra_quantity' => 1,
        'extra_image_price' => 275000,
        'discount_type' => 'fixed',
        'discount_value' => 25000,
        'discount_amount' => 50000,
        'line_total' => 500000,
    ]);

    return $order->fresh();
}

/**
 * Gọi endpoint thật, bắt lại data controller truyền xuống blade rồi render HTML.
 *
 * Kiểm HTML thay vì byte PDF — xem docblock `InvoicePdfRushSurchargeTest`.
 *
 * @return array{0: string, 1: array<string, mixed>, 2: TestResponse}
 */
function renderDiscountRowInvoice(Order $order, array $query = []): array
{
    $captured = [];

    View::composer(INVOICE_DISCOUNT_ROW_VIEW, function ($view) use (&$captured) {
        $captured = $view->getData();
    });

    $url = '/api/v1/user/orders/'.$order->id.'/invoice';

    if ($query !== []) {
        $url .= '?'.http_build_query($query);
    }

    $response = test()->get($url);

    expect($captured)->not->toBeEmpty('Controller không render view hoá đơn.');

    return [View::make(INVOICE_DISCOUNT_ROW_VIEW, $captured)->render(), $captured, $response];
}

it('mặc định KHÔNG in dòng chiết khấu trên hoá đơn khách tải về', function () {
    $owner = createDiscountRowOwner();
    $order = createDiscountRowOrder($owner);

    Sanctum::actingAs($owner);

    [$html, $data, $response] = renderDiscountRowInvoice($order);

    $response->assertOk();

    expect($data['showDiscount'])->toBeFalse()
        // Số tiền chiết khấu vẫn tính ra (view khác dùng), chỉ là không in.
        ->and($data['discountTotal'])->toBe(50000);

    expect($html)->not->toContain('Chiết khấu khách hàng')
        // Nhãn cũ cũng phải biến mất hẳn, đừng để hai nhãn cùng tồn tại.
        ->and($html)->not->toContain('đã trừ vào đơn giá');

    /*
     * Ẩn dòng khác hẳn với bỏ trừ chiết khấu: cột "Thành tiền" vẫn là số RÒNG, nên
     * "Cộng tiền hàng" cộng thẳng ra "Tổng cộng" mà không cần khoản trừ nào ở giữa.
     * (Cách chia dòng chính / dòng phụ do `InvoiceLineQuantityTest` canh, không phải bài này.)
     */
    expect($data['subtotal'])->toBe(500000)
        ->and($data['total'])->toBe(500000)
        ->and(array_sum(array_column($data['lines'], 'amount')))->toBe(500000)
        ->and($html)->toContain('500.000');
});

it('tích ô thì in dòng "Chiết khấu khách hàng" mà không đổi tổng tiền', function () {
    $owner = createDiscountRowOwner();
    $order = createDiscountRowOrder($owner);

    Sanctum::actingAs($owner);

    [$html, $data] = renderDiscountRowInvoice($order, ['show_discount' => 1]);

    expect($data['showDiscount'])->toBeTrue();

    expect($html)->toContain('Chiết khấu khách hàng:')
        ->and($html)->toContain('50.000')
        // Ô tích chỉ đổi CÁCH IN, không đổi tiền.
        ->and($html)->toContain('500.000');
});

it('không bật dòng chiết khấu vì chuỗi "false" — bẫy (bool) "false"', function () {
    $owner = createDiscountRowOwner();
    $order = createDiscountRowOrder($owner);

    Sanctum::actingAs($owner);

    /*
     * `(bool) "false"` là `true`. Đọc cờ bằng ép kiểu thay vì
     * `filter_var(..., FILTER_VALIDATE_BOOLEAN)` thì mọi hoá đơn gọi kèm `show_discount=false`
     * sẽ HIỆN dòng chiết khấu — ngược hẳn ý người gọi, không lỗi nào báo (bẫy #20).
     */
    foreach (['false', '0', ''] as $value) {
        [$html, $data] = renderDiscountRowInvoice($order, ['show_discount' => $value]);

        expect($data['showDiscount'])->toBeFalse()
            ->and($html)->not->toContain('Chiết khấu khách hàng');
    }
});

it('in dòng "công nợ cũ" ngay trên dòng tổng cộng', function () {
    $owner = createDiscountRowOwner();
    $order = createDiscountRowOrder($owner);

    Sanctum::actingAs($owner);

    [$html, $data] = renderDiscountRowInvoice($order);

    /*
     * Công nợ cũ để 0 cho tới khi nối xong sổ công nợ bên kế toán — cùng quy ước với bản in
     * kế toán, để hai tờ giấy của cùng một đơn không nói hai con số khác nhau.
     */
    expect($data['previousDebt'])->toBe(0);

    expect($html)->toContain('Công nợ cũ:')
        ->and(mb_strpos($html, 'Công nợ cũ:'))->toBeLessThan(mb_strpos($html, 'Tổng cộng tiền hàng:'));
});
