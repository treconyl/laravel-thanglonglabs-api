<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Modules\Admin\Models\SettingField;

uses(RefreshDatabase::class);

/**
 * Phần đầu hoá đơn PDF khách tải về (`GET /v1/user/orders/{id}/invoice`):
 * logo, thông tin công ty lấy từ setting field, và "Tên lô hàng" (tên cô dâu &
 * chú rể khách nhập lúc tạo đơn).
 *
 * Cách kiểm tra bám theo `InvoicePdfRushSurchargeTest`: gọi ĐÚNG endpoint thật
 * để controller tự dựng dữ liệu, bắt lại data truyền xuống view rồi render
 * chính blade đó ra HTML — không moi chữ khỏi byte PDF (dompdf nén + subset font).
 */
const INVOICE_HEADER_VIEW = 'invoices.sales-invoice';

function createInvoiceHeaderOwner(string $suffix): User
{
    return User::query()->create([
        'name' => 'Invoice Header Owner'.$suffix,
        'username' => 'invoice-header'.$suffix,
        'email' => 'invoice-header'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0917000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ])->fresh();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function createInvoiceHeaderOrder(User $owner, array $attributes = []): Order
{
    $order = Order::query()->create(array_merge([
        'code' => 'OD'.substr(md5($owner->id.uniqid()), 0, 8),
        'user_id' => $owner->id,
        'status' => Order::STATUS_PRODUCED,
        'total_amount' => 120000,
        'customer_name' => 'Tài Khoản Test',
    ], $attributes));

    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_code' => 'INVHDR1',
        'product_name' => 'San pham test',
        'base_price' => 120000,
        'quantity' => 1,
        'line_total' => 120000,
    ]);

    return $order->fresh();
}

/**
 * Đặt giá trị setting field như khi admin sửa trong trang cấu hình.
 *
 * Group `company-info` + 3 field đã do migration dựng sẵn (RefreshDatabase chạy
 * migration), nên ở đây chỉ cập nhật value — và bắt buộc xoá cache vì
 * `get_setting_from_cache()` dùng `Cache::rememberForever`.
 *
 * @param  array<string, string>  $values
 */
function setCompanyInfoSettings(array $values): void
{
    foreach ($values as $slug => $value) {
        $updated = DB::table('setting_fields')
            ->where('slug', $slug)
            ->update(['value' => $value, 'updated_at' => now()]);

        expect($updated)->toBe(1, "Thiếu setting field `{$slug}` — migration company-info chưa chạy?");
    }

    forget_settings_cache();
}

/**
 * @return array{0: string, 1: array<string, mixed>}
 */
function renderInvoiceHeaderHtmlFor(Order $order): array
{
    $captured = [];

    View::composer(INVOICE_HEADER_VIEW, function ($view) use (&$captured) {
        $captured = $view->getData();
    });

    $response = test()->get('/api/v1/user/orders/'.$order->id.'/invoice');
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');
    expect($captured)->not->toBeEmpty('Controller không render view hoá đơn.');

    return [View::make(INVOICE_HEADER_VIEW, $captured)->render(), $captured];
}

it('in địa chỉ công ty lấy từ setting field', function () {
    setCompanyInfoSettings([
        'company_name' => config('company.legal_name'),
        'company_address' => '1 Example Street, Example City',
    ]);

    $owner = createInvoiceHeaderOwner('-addr');
    $order = createInvoiceHeaderOrder($owner, ['province' => 'Hà Nội']);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['company']['address'])->toBe('1 Example Street, Example City');
    expect($html)->toContain('1 Example Street, Example City');

    // Hai dòng địa chỉ phải phân biệt được bên bán / bên mua, không cùng nhãn.
    expect($html)->toContain('Địa chỉ người bán:')
        ->and($html)->toContain('Địa chỉ người mua:');
    expect(mb_strpos($html, 'Địa chỉ người bán:'))
        ->toBeLessThan(mb_strpos($html, 'Địa chỉ người mua:'));
});

it('không in nhãn địa chỉ cụt lủn khi setting field công ty còn trống', function () {
    // Đúng trạng thái production trước bản vá: hoá đơn in ra một dòng địa chỉ
    // trắng trơn ngay dưới tên công ty.
    setCompanyInfoSettings(['company_address' => '']);

    $owner = createInvoiceHeaderOwner('-noaddr');
    $order = createInvoiceHeaderOrder($owner, ['province' => 'Hà Nội']);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['company']['address'])->toBe('');

    // Chỉ còn dòng địa chỉ của người mua.
    expect($html)->not->toContain('Địa chỉ người bán:')
        ->and($html)->toContain('Địa chỉ người mua:');
});

it('in "Tên lô hàng" bằng couple_name ngay dưới họ tên người mua hàng', function () {
    $owner = createInvoiceHeaderOwner('-couple');
    $order = createInvoiceHeaderOrder($owner, ['couple_name' => 'Minh & Lan', 'province' => 'Hà Nội']);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['coupleName'])->toBe('Minh & Lan');
    expect($html)->toContain('Tên lô hàng:');

    // Chèn đúng giữa "Họ tên người mua hàng" và địa chỉ người mua.
    expect(mb_strpos($html, 'Họ tên người mua hàng:'))
        ->toBeLessThan(mb_strpos($html, 'Tên lô hàng:'));
    expect(mb_strpos($html, 'Tên lô hàng:'))
        ->toBeLessThan(mb_strpos($html, 'Địa chỉ người mua:'));
});

it('ghép groom & bride cho đơn cũ chưa có couple_name', function () {
    $owner = createInvoiceHeaderOwner('-legacy-couple');
    $order = createInvoiceHeaderOrder($owner, [
        'couple_name' => null,
        'groom_name' => 'Minh',
        'bride_name' => 'Lan',
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['coupleName'])->toBe('Minh & Lan');
    expect($html)->toContain('Tên lô hàng:');
});

it('bỏ hẳn dòng "Tên lô hàng" khi đơn không có tên cô dâu chú rể', function () {
    $owner = createInvoiceHeaderOwner('-nocouple');
    $order = createInvoiceHeaderOrder($owner);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['coupleName'])->toBeNull();
    expect($html)->not->toContain('Tên lô hàng:');
});

it('nhúng logo bằng đường dẫn file thật (dompdf tắt enable_remote)', function () {
    $owner = createInvoiceHeaderOwner('-logo');
    $order = createInvoiceHeaderOrder($owner);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['logoPath'])->toBe(public_path('brand/logo-512.png'));
    expect(is_file($data['logoPath']))->toBeTrue('Thiếu file logo trong public/brand.');

    // Phải là đường dẫn file trong chroot (base_path), không phải URL —
    // dompdf `enable_remote` = false sẽ bỏ qua ảnh từ URL.
    expect($html)->toContain('src="'.public_path('brand/logo-512.png').'"');
    expect($data['logoPath'])->toStartWith(base_path());
});

it('xoá cache khi admin lưu setting field, hoá đơn đọc ngay giá trị mới', function () {
    // `get_setting_from_cache()` dùng Cache::rememberForever — trước bản vá,
    // admin sửa địa chỉ trong trang cài đặt thì DB đổi nhưng hoá đơn in mãi
    // giá trị cũ vì không đường ghi nào xoá cache.
    $owner = createInvoiceHeaderOwner('-cache');
    $order = createInvoiceHeaderOrder($owner);

    Sanctum::actingAs($owner);

    setCompanyInfoSettings(['company_address' => 'Địa chỉ CŨ']);
    [$html] = renderInvoiceHeaderHtmlFor($order);
    expect($html)->toContain('Địa chỉ CŨ');

    // Lưu qua Eloquent y như SettingController::updateAll(), KHÔNG tự gọi
    // forget_settings_cache() — model phải tự lo.
    $field = SettingField::query()->where('slug', 'company_address')->firstOrFail();
    $field->value = 'Địa chỉ MỚI';
    $field->save();

    [$html] = renderInvoiceHeaderHtmlFor($order);
    expect($html)->toContain('Địa chỉ MỚI')
        ->and($html)->not->toContain('Địa chỉ CŨ');
});

/*
 * ------------------------------------------------------------------------------------------
 * Địa chỉ người mua in LẶP HAI LẦN — `delivery_address` vốn đã là chuỗi ghép sẵn
 * "address_line, province", nối thêm hai cột đó lần nữa ra "LÊ TRỌNG TẤN, HÀ NỘI, LÊ TRỌNG
 * TẤN, HÀ NỘI". Đo sổ thật 10/09/2026: 1.344/1.900 đơn dính.
 * ------------------------------------------------------------------------------------------
 */

it('in địa chỉ người mua ĐÚNG MỘT LẦN khi delivery_address đã ghép sẵn tỉnh', function () {
    $owner = createInvoiceHeaderOwner('-diachi1');
    $order = createInvoiceHeaderOrder($owner, [
        'delivery_address' => 'LÊ TRỌNG TẤN, HÀ NỘI',
        'address_line' => 'LÊ TRỌNG TẤN',
        'province' => 'HÀ NỘI',
    ]);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['customerAddress'])->toBe('LÊ TRỌNG TẤN, HÀ NỘI')
        ->and(mb_substr_count($html, 'LÊ TRỌNG TẤN'))->toBe(1)
        ->and(mb_substr_count($html, 'HÀ NỘI'))->toBe(1);
});

it('ghép từ address_line + province khi đơn chưa có delivery_address', function () {
    // 556/1.900 đơn trên sổ thật để trống `delivery_address` — bỏ hẳn hai cột kia là mất
    // sạch địa chỉ của chừng ấy đơn.
    $owner = createInvoiceHeaderOwner('-diachi2');
    $order = createInvoiceHeaderOrder($owner, [
        'delivery_address' => null,
        'address_line' => 'SỐ 12 NGÕ 5',
        'province' => 'BẮC NINH',
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['customerAddress'])->toBe('SỐ 12 NGÕ 5, BẮC NINH');
});

it('vẫn bổ sung mảnh còn THIẾU chứ không cắt cụt địa chỉ', function () {
    // Đơn nhập tay có thể chỉ điền một nửa. Mất tỉnh trên hoá đơn giao khách tệ hơn in thừa.
    $owner = createInvoiceHeaderOwner('-diachi3');
    $order = createInvoiceHeaderOrder($owner, [
        'delivery_address' => 'SỐ 7 PHỐ HUẾ',
        'address_line' => 'SỐ 7 PHỐ HUẾ',
        'province' => 'HÀ NỘI',
    ]);

    Sanctum::actingAs($owner);

    [, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['customerAddress'])->toBe('SỐ 7 PHỐ HUẾ, HÀ NỘI');
});

it('ẩn hẳn dòng địa chỉ / điện thoại người mua khi trống, không in nhãn kèm "-"', function () {
    $owner = createInvoiceHeaderOwner('-nocontact');
    $order = createInvoiceHeaderOrder($owner);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceHeaderHtmlFor($order);

    expect($data['customerAddress'])->toBeEmpty()
        ->and($data['customerPhone'])->toBeEmpty();
    expect($html)->not->toContain('Địa chỉ người mua:')
        ->and($html)->not->toContain('Điện thoại:')
        ->and($html)->toContain('Họ tên người mua hàng:');
});

it('"Đơn vị bán hàng" rơi về COMPANY_LEGAL_NAME rồi tên thương hiệu khi setting còn trống', function () {
    setCompanyInfoSettings(['company_name' => '']);
    config(['company.legal_name' => '', 'brand.name' => 'Brand Test']);

    $owner = createInvoiceHeaderOwner('-seller');
    $order = createInvoiceHeaderOrder($owner);

    Sanctum::actingAs($owner);

    [$html, $data] = renderInvoiceHeaderHtmlFor($order);
    expect($data['company']['name'])->toBe('Brand Test');
    expect($html)->toContain('Đơn vị bán hàng:');

    config(['company.legal_name' => 'Legal Test Co']);
    [, $data] = renderInvoiceHeaderHtmlFor($order);
    expect($data['company']['name'])->toBe('Legal Test Co');
});
