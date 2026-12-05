<?php

/**
 * CHÍNH SÁCH KHÁCH HÀNG — "THANH TOÁN TRƯỚC KHI SẢN XUẤT" (khách chốt 13/09/2026).
 *
 *  - Đơn của khách thuộc diện này đứng ở "Nhận in" với nhãn CHỜ THANH TOÁN và KHÔNG bao giờ
 *    tự sang "Đang in" (quy tắc 2).
 *  - Chỉ nút "[ĐÃ NHẬN TIỀN]" mở khoá (quy tắc 3); lần bấm ghi nhân viên + thời gian (quy
 *    tắc 5); đã nhận tiền thì không có đường quay lại "chờ thanh toán".
 *  - Cờ chép lên ĐƠN lúc đặt (quy tắc 4): đổi chính sách về sau không đụng tới đơn cũ.
 *
 * Mọi cửa đẩy đơn vào sản xuất đều phải bị chặn — job xử lý AI, job gửi ảnh xuống xưởng,
 * callback Workshop, nút chuyển bước / kéo thả / gửi lại / tách đơn ở admin, app xưởng. Thiếu
 * một cửa là đơn chưa trả tiền lọt vào in.
 */

use App\Events\Order\OrderSplit;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Jobs\Order\StartOrderProcessingJob;
use App\Jobs\PrintOrderReceiptJob;
use App\Models\Address;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use App\Services\Order\OrderPaymentConfirmationService;
use App\Services\Order\ProductionStatusSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const PBP_CALLBACK_TOKEN = 'pbp-callback-token';

/** Khách (chủ shop) — mặc định THUỘC diện thanh toán trước khi sản xuất. */
function pbpCustomer(string $suffix, bool $prepay = true, float $percent = 0): User
{
    $customer = User::query()->create([
        'name' => 'Khach '.$suffix,
        'shop_name' => 'Shop '.$suffix,
        'username' => 'pbp-'.$suffix,
        'email' => 'pbp-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0951000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]);

    // Hai cột chính sách CỐ Ý không fillable.
    $customer->forceFill([
        'price_adjustment' => $percent,
        'payment_before_production' => $prepay,
    ])->save();

    Address::query()->create([
        'user_id' => $customer->id,
        'name' => 'Shop '.$suffix,
        'phone' => '0900000001',
        'address_type' => 'company',
        'address_line' => '12 Nguyen Hue',
        'province' => 'Ho Chi Minh',
        'postal_code' => '700000',
        'is_default' => true,
    ]);

    return $customer->fresh();
}

/**
 * Nhân sự nội bộ, mặc định có quyền `update-order` (quyền gác nút "Đã nhận tiền").
 *
 * @param  array<int, string>  $permissionKeys
 */
function pbpStaff(string $suffix, array $permissionKeys = ['update-order']): User
{
    $staff = User::query()->create([
        'name' => 'Nhan su '.$suffix,
        'username' => 'pbp-staff-'.$suffix,
        'email' => 'pbp-staff-'.$suffix.'@example.com',
        'phone' => fake()->unique()->numerify('0952000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);

    if ($permissionKeys !== []) {
        $role = Role::query()->create(['name' => 'Role '.$suffix, 'description' => 'test']);
        foreach ($permissionKeys as $key) {
            $permission = Permission::query()->firstOrCreate(['key' => $key], ['name' => $key]);
            $role->permissions()->attach($permission->id);
        }
        $staff->roles()->attach($role->id);
    }

    return $staff->fresh();
}

function pbpProduct(): Product
{
    static $seq = 0;
    $seq++;

    $category = ProductCategory::query()->create(['code' => 'PBP'.$seq, 'name' => 'Hang test thanh toan '.$seq, 'is_active' => true]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => FaceType::query()->create(['code' => 'BF'.$seq, 'name' => '4K', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'BG'.$seq, 'name' => 'Khong vien', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'BT'.$seq, 'name' => 'Khong khung', 'is_active' => true])->id,
        'code' => 'PBPP'.$seq,
        'name' => 'San pham thanh toan '.$seq,
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 100000,
        'quantity' => 1,
        'extra_image_price' => 0,
        'is_active' => true,
    ]);
}

/**
 * Đơn dựng thẳng — đang kiểm tầng CHẶN, không phải luồng tạo đơn. Mặc định: đơn của khách
 * thuộc diện thanh toán trước, chưa nhận tiền, đang ở "Nhận in".
 *
 * @param  array<string, mixed>  $overrides  ghi bằng forceCreate (gồm cả cột không fillable)
 */
function pbpOrder(User $owner, array $overrides = [], int $items = 1): Order
{
    $order = Order::query()->forceCreate(array_merge([
        'code' => 'PB'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
        'user_id' => $owner->id,
        'status' => Order::STATUS_CREATED,
        'sort_order' => 1,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'customer_name' => $owner->name,
        'customer_phone' => $owner->phone,
        'shop_name' => $owner->shop_name,
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901111111',
        'delivery_address' => '1 Duong Test',
        'rush' => false,
        'rush_surcharge' => 0,
        'color_test' => false,
        'split_delivery' => false,
        'accountant_synced_at' => now(),
        'price_adjustment_applied' => 0,
        'payment_required_before_production' => true,
    ], $overrides));

    $total = 0;
    for ($i = 1; $i <= $items; $i++) {
        $linePrice = 100000 * $i;
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_code' => 'SKU-PBP-'.$i,
            'product_name' => 'San pham '.$i,
            'width_cm' => 20,
            'height_cm' => 30,
            'base_price' => $linePrice,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 1,
            'extra_quantity' => 0,
            'extra_image_price' => 0,
            'line_total' => $linePrice,
            'status' => $order->status,
            'has_stand' => false,
            'stand_price' => 0,
            'box_price' => 0,
            'images' => [],
        ]);
        $total += $linePrice;
    }

    $order->forceFill(['total_amount' => $total])->save();

    return $order->fresh();
}

/** Khách đặt đơn qua đúng API web. */
function pbpPlaceOrder(Product $product)
{
    Storage::fake('public');
    $folder = auth()->user()->draftFolder();
    Storage::disk('public')->put($folder.'/uploads/pbp.jpg', 'image');

    return test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Giao Shop',
        'delivery_phone' => '0900000001',
        'delivery_address' => '12 Nguyen Hue, Ho Chi Minh',
        'couple_name' => 'Chu re & Co dau',
        'bride_name' => 'Co dau',
        'groom_name' => 'Chu re',
        'items' => [[
            'product_id' => $product->id,
            'quantity' => 1,
            'images' => ['/storage/'.$folder.'/uploads/pbp.jpg'],
        ]],
    ]);
}

function pbpCallback(Order $order)
{
    return test()->withHeader('X-WORKSHOP-TOKEN', PBP_CALLBACK_TOKEN)->postJson('/api/workshop/callback', [
        'order_code' => $order->code,
        'status' => 'success',
        'processed' => 3,
        'failed' => 0,
        'message' => 'ok',
    ]);
}

function pbpConfirmedNotes(Order $order): int
{
    return OrderStatusLog::query()
        ->where('order_id', $order->id)
        ->where('note', OrderPaymentConfirmationService::CONFIRMED_NOTE)
        ->count();
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Đặt đơn — chép cờ, giữ đơn lại
// ─────────────────────────────────────────────────────────────────────────────

it('khách thuộc diện thanh toán trước đặt đơn: đơn chép cờ, ghi chú chờ thanh toán, job không claim được', function () {
    Bus::fake();
    $owner = pbpCustomer('dat');
    $product = pbpProduct();

    Sanctum::actingAs($owner);
    pbpPlaceOrder($product)->assertOk()->assertJsonPath('status', true);

    $order = Order::query()->where('user_id', $owner->id)->latest('id')->firstOrFail();

    expect($order->status)->toBe(Order::STATUS_CREATED)
        ->and($order->payment_required_before_production)->toBeTrue()
        ->and($order->payment_confirmed)->toBeFalse()
        ->and($order->isAwaitingPayment())->toBeTrue()
        ->and(OrderStatusLog::query()
            ->where('order_id', $order->id)
            ->where('note', 'like', '%Đơn chờ thanh toán%')
            ->exists())->toBeTrue();

    // Job hẹn giờ tới lượt: KHÔNG claim, KHÔNG gửi ảnh xuống xưởng.
    (new StartOrderProcessingJob($order->id))->handle();

    expect($order->fresh()->ai_dispatched_at)->toBeNull();
    Bus::assertNotDispatched(ComposeOrderImagesJob::class);

    // Khách xem đơn: KHÔNG thấy gì về chờ thanh toán (nhân viên tự liên lạc — OrderResource
    // chỉ trả các cờ này cho nhân sự), cũng không thấy % điều chỉnh hay dấu vết nhận tiền.
    $this->getJson("/api/v1/user/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('result.awaiting_payment', false)
        ->assertJsonPath('result.payment_required_before_production', false)
        ->assertJsonPath('result.payment_confirmed', false)
        ->assertJsonMissingPath('result.price_adjustment_applied')
        ->assertJsonMissingPath('result.payment_confirmation');
});

it('khách KHÔNG thuộc diện: đơn chạy như cũ', function () {
    Bus::fake();
    $owner = pbpCustomer('thuong', prepay: false);
    $product = pbpProduct();

    Sanctum::actingAs($owner);
    pbpPlaceOrder($product)->assertOk()->assertJsonPath('status', true);

    $order = Order::query()->where('user_id', $owner->id)->latest('id')->firstOrFail();

    expect($order->payment_required_before_production)->toBeFalse()
        ->and($order->isAwaitingPayment())->toBeFalse();

    (new StartOrderProcessingJob($order->id))->handle();

    expect($order->fresh()->ai_dispatched_at)->not->toBeNull();
    Bus::assertDispatched(ComposeOrderImagesJob::class);
});

it('đổi chính sách SAU khi đặt không gỡ khoá đơn cũ, cũng không khoá đơn cũ', function () {
    $prepayOwner = pbpCustomer('doi-a');
    $held = pbpOrder($prepayOwner);
    $prepayOwner->forceFill(['payment_before_production' => false])->save();

    $freeOwner = pbpCustomer('doi-b', prepay: false);
    $free = pbpOrder($freeOwner, ['payment_required_before_production' => false]);
    $freeOwner->forceFill(['payment_before_production' => true])->save();

    expect($held->fresh()->requiresPaymentConfirmation())->toBeTrue()
        ->and($free->fresh()->requiresPaymentConfirmation())->toBeFalse();
});

it('khách bấm "xác nhận xử lý ngay": được ghi nhận nhưng không đẩy vào xử lý, và được báo đúng', function () {
    Bus::fake();
    $owner = pbpCustomer('xacnhan');
    $order = pbpOrder($owner);

    Sanctum::actingAs($owner);

    $this->postJson("/api/v1/user/orders/{$order->id}/confirm")
        ->assertOk()
        ->assertJsonPath('status', true)
        // Không báo chờ thanh toán lên phía khách (UserOrderController::confirmNow); đơn vẫn bị giữ.
        ->assertJsonPath('message', 'Đã xác nhận, đơn được đưa vào xử lý ngay.');

    Bus::assertNotDispatchedSync(StartOrderProcessingJob::class);
    Bus::assertNotDispatched(StartOrderProcessingJob::class);
    expect($order->fresh()->ai_dispatched_at)->toBeNull();
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. "[ĐÃ NHẬN TIỀN]"
// ─────────────────────────────────────────────────────────────────────────────

it('"Đã nhận tiền" ghi người + giờ + hình thức/số tiền, có dòng timeline và đưa đơn vào xử lý', function () {
    // StartOrderProcessingJob chạy THẬT; chỉ fake ba job con của nó.
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class, PrintOrderReceiptJob::class]);

    $order = pbpOrder(pbpCustomer('nhantien'));
    $staff = pbpStaff('thungan');

    Sanctum::actingAs($staff);

    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment", [
        'payment_method' => 'bank_transfer',
        'payment_amount' => 1250000,
        'payment_note' => 'CK Vietcombank 13/09',
    ])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('message', 'Đã xác nhận nhận tiền. Đơn được phép sản xuất.')
        ->assertJsonPath('result.order.awaiting_payment', false)
        ->assertJsonPath('result.order.payment_confirmed', true)
        ->assertJsonPath('result.order.payment_confirmation.confirmed_by', $staff->id)
        ->assertJsonPath('result.order.payment_confirmation.confirmed_by_name', $staff->name)
        ->assertJsonPath('result.order.payment_confirmation.method', 'bank_transfer')
        ->assertJsonPath('result.order.payment_confirmation.method_label', 'Chuyển khoản')
        ->assertJsonPath('result.order.payment_confirmation.amount', 1250000)
        ->assertJsonPath('result.order.payment_confirmation.note', 'CK Vietcombank 13/09');

    $fresh = $order->fresh();
    expect($fresh->payment_confirmed)->toBeTrue()
        ->and($fresh->payment_confirmed_by)->toBe($staff->id)
        ->and($fresh->payment_confirmed_at)->not->toBeNull()
        ->and($fresh->payment_method)->toBe('bank_transfer')
        ->and($fresh->payment_amount)->toBe(1250000)
        ->and($fresh->requiresPaymentConfirmation())->toBeFalse()
        // Được claim ngay trong request ⇒ ảnh đi xuống xưởng.
        ->and($fresh->ai_dispatched_at)->not->toBeNull()
        ->and(pbpConfirmedNotes($order))->toBe(1)
        ->and(OrderStatusLog::query()
            ->where('order_id', $order->id)
            ->where('note', OrderPaymentConfirmationService::CONFIRMED_NOTE)
            ->value('user_id'))->toBe($staff->id);

    Bus::assertDispatched(ComposeOrderImagesJob::class);

    // Màn chi tiết admin đọc lại được dấu vết.
    $this->getJson("/api/v1/admin/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('result.order.payment_confirmation.confirmed_by_name', $staff->name)
        ->assertJsonPath('result.order.price_adjustment_applied', 0);
});

it('bấm "Đã nhận tiền" lần hai không ghi đè người/giờ của lần đầu', function () {
    Bus::fake();
    $order = pbpOrder(pbpCustomer('hailan'));
    $first = pbpStaff('lanmot');
    $second = pbpStaff('lanhai');

    Sanctum::actingAs($first);
    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment", ['payment_amount' => 500000])
        ->assertOk()
        ->assertJsonPath('status', true);

    $confirmedAt = $order->fresh()->payment_confirmed_at;

    $this->travel(5)->minutes();

    Sanctum::actingAs($second);
    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment", ['payment_amount' => 999])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('message', 'Đơn đã được xác nhận nhận tiền trước đó.');

    $fresh = $order->fresh();
    expect($fresh->payment_confirmed_by)->toBe($first->id)
        ->and($fresh->payment_amount)->toBe(500000)
        ->and($fresh->payment_confirmed_at->equalTo($confirmedAt))->toBeTrue()
        ->and(pbpConfirmedNotes($order))->toBe(1);

    Bus::assertDispatchedSyncTimes(StartOrderProcessingJob::class, 1);
});

it('nhân sự không có quyền sửa đơn, và tài khoản khách, không bấm được "Đã nhận tiền" (403)', function () {
    $owner = pbpCustomer('403');
    $order = pbpOrder($owner);

    Sanctum::actingAs(pbpStaff('khongquyen', []));
    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment")->assertForbidden();

    Sanctum::actingAs($owner);
    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment")->assertForbidden();

    expect($order->fresh()->payment_confirmed)->toBeFalse();
});

it('từ chối hình thức thanh toán lạ và số tiền âm (422)', function () {
    $order = pbpOrder(pbpCustomer('422'));

    Sanctum::actingAs(pbpStaff('422'));

    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment", ['payment_method' => 'bitcoin'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('payment_method');

    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment", ['payment_amount' => -1])
        ->assertStatus(422)
        ->assertJsonValidationErrors('payment_amount');

    expect($order->fresh()->payment_confirmed)->toBeFalse();
});

it('đơn không thuộc diện thanh toán trước, hoặc đã huỷ, không xác nhận được', function () {
    Bus::fake();
    Sanctum::actingAs(pbpStaff('khongdien'));

    $free = pbpOrder(pbpCustomer('tudo', prepay: false), ['payment_required_before_production' => false]);
    $this->postJson("/api/v1/admin/orders/{$free->id}/confirm-payment")
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', 'Đơn này không thuộc diện thanh toán trước khi sản xuất.');

    $cancelled = pbpOrder(pbpCustomer('dahuy'), ['status' => Order::STATUS_CANCELLED]);
    $this->postJson("/api/v1/admin/orders/{$cancelled->id}/confirm-payment")
        ->assertOk()
        ->assertJsonPath('status', false);

    expect($free->fresh()->payment_confirmed)->toBeFalse()
        ->and($cancelled->fresh()->payment_confirmed)->toBeFalse()
        ->and(pbpConfirmedNotes($free) + pbpConfirmedNotes($cancelled))->toBe(0);

    Bus::assertNotDispatchedSync(StartOrderProcessingJob::class);
});

it('ảnh xử lý xong khi đơn còn chờ tiền: đứng ở Nhận in; bấm "Đã nhận tiền" thì sang Đang in', function () {
    Bus::fake();
    config([
        'services.workshop.callback_token' => PBP_CALLBACK_TOKEN,
        'services.workshop.success_status' => Order::STATUS_PRINTING,
    ]);

    // Đơn đã lỡ được đẩy xuống xưởng bằng đường khác (ai_dispatched_at có giá trị).
    $order = pbpOrder(pbpCustomer('callback'), ['ai_dispatched_at' => now()]);

    pbpCallback($order)->assertOk();
    pbpCallback($order)->assertOk(); // callback về lặp lại

    expect($order->fresh()->status)->toBe(Order::STATUS_CREATED)
        ->and(OrderStatusLog::query()
            ->where('order_id', $order->id)
            ->where('note', Order::PAYMENT_HOLD_READY_NOTE)
            ->count())->toBe(1);

    Sanctum::actingAs(pbpStaff('callback'));

    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment")
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.order.status', Order::STATUS_PRINTING);

    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTING)
        ->and(OrderStatusLog::query()
            ->where('order_id', $order->id)
            ->where('status', Order::STATUS_PRINTING)
            ->exists())->toBeTrue();
});

it('admin: chuyển bước / kéo thả / gửi lại xuống đều bị chặn — chỉ được huỷ; nhận tiền rồi thì chuyển được', function () {
    Bus::fake();
    Sanctum::actingAs(pbpStaff('chan'));

    $order = pbpOrder(pbpCustomer('chan'));

    $this->postJson("/api/v1/admin/orders/{$order->id}/next-status")
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', Order::PAYMENT_HOLD_MESSAGE);

    foreach ([Order::STATUS_PRINTING, Order::STATUS_PRINTED, Order::STATUS_IN_PRODUCTION, Order::STATUS_PRODUCED, Order::STATUS_DELIVERING] as $target) {
        $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => $target])
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', Order::PAYMENT_HOLD_MESSAGE);
    }

    $this->postJson("/api/v1/admin/orders/{$order->id}/resend-compose")
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', Order::PAYMENT_HOLD_MESSAGE);

    Bus::assertNotDispatched(ComposeOrderImagesJob::class);
    expect($order->fresh()->status)->toBe(Order::STATUS_CREATED);

    // Nhận tiền rồi ⇒ kéo sang "Đang in" được (quy tắc 3) — once the queued
    // StartOrderProcessingJob has claimed the order (faked here, so claim it by hand).
    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment")->assertJsonPath('status', true);
    $order->fresh()->forceFill(['ai_dispatched_at' => now()])->save();
    $this->postJson("/api/v1/admin/orders/{$order->id}/status", ['status' => Order::STATUS_PRINTING])
        ->assertOk()
        ->assertJsonPath('status', true);
    expect($order->fresh()->status)->toBe(Order::STATUS_PRINTING);

    // Đơn chờ tiền khác: HUỶ vẫn được.
    $other = pbpOrder(pbpCustomer('chan-huy'));
    $this->postJson("/api/v1/admin/orders/{$other->id}/status", ['status' => Order::STATUS_CANCELLED])
        ->assertOk()
        ->assertJsonPath('status', true);

    $cancelled = $other->fresh();
    expect($cancelled->status)->toBe(Order::STATUS_CANCELLED)
        ->and($cancelled->isAwaitingPayment())->toBeFalse();
});

it('app xưởng không đi được bước nào với đơn chờ tiền', function () {
    Bus::fake();
    $order = pbpOrder(pbpCustomer('xuong'));

    expect((new ProductionStatusSync)->walkTo($order, Order::STATUS_PRODUCED))->toBeFalse()
        ->and($order->fresh()->status)->toBe(Order::STATUS_CREATED);

    Sanctum::actingAs(pbpStaff('xuong', []));

    $this->postJson("/api/v1/user/orders/{$order->id}/produced")
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', Order::PAYMENT_HOLD_MESSAGE);

    expect($order->fresh()->status)->toBe(Order::STATUS_CREATED);
});

it('job gửi ảnh xuống xưởng tự bỏ qua đơn chờ tiền', function () {
    Http::fake();
    Log::spy();

    $order = pbpOrder(pbpCustomer('compose'));

    app()->call([new ComposeOrderImagesJob($order), 'handle']);

    Log::shouldHaveReceived('info')
        ->withArgs(fn ($message) => str_contains((string) $message, 'Bỏ qua: đơn chờ thanh toán trước khi sản xuất'))
        ->once();
    Http::assertNothingSent();
});

it('tách đơn: chặn khi còn chờ tiền; nhận tiền rồi thì đơn con mang theo chính sách và dấu vết xác nhận', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $order = pbpOrder(pbpCustomer('tach', percent: 20), [
        'status' => Order::STATUS_IN_PRODUCTION,
        'price_adjustment_applied' => 20,
    ], items: 2);
    $staff = pbpStaff('tach');
    $items = $order->items()->orderBy('id')->get();

    Sanctum::actingAs($staff);

    $payload = [
        'order_item_ids' => [$items[0]->id],
        'new_status' => Order::STATUS_PRODUCED,
        'note' => 'Giao truoc',
    ];

    $this->postJson("/api/v1/admin/orders/{$order->id}/split", $payload)
        ->assertOk()
        ->assertJsonPath('status', false)
        ->assertJsonPath('message', Order::PAYMENT_HOLD_MESSAGE);
    expect(Order::query()->where('parent_order_id', $order->id)->exists())->toBeFalse();

    $this->postJson("/api/v1/admin/orders/{$order->id}/confirm-payment", [
        'payment_method' => 'cash',
        'payment_amount' => 300000,
    ])->assertJsonPath('status', true);

    $this->postJson("/api/v1/admin/orders/{$order->id}/split", $payload)
        ->assertOk()
        ->assertJsonPath('status', true);

    $child = Order::query()->where('parent_order_id', $order->id)->firstOrFail();

    expect($child->priceAdjustmentPercent())->toBe(20.0)
        ->and($child->payment_required_before_production)->toBeTrue()
        ->and($child->payment_confirmed)->toBeTrue()
        ->and($child->payment_confirmed_by)->toBe($staff->id)
        ->and($child->payment_confirmed_at)->not->toBeNull()
        ->and($child->payment_method)->toBe('cash')
        // Tiền đã thu nằm ở đơn gốc — chép sang là đếm hai lần.
        ->and($child->payment_amount)->toBeNull()
        ->and($child->payment_note)->toBe(sprintf('Đã thanh toán cùng đơn gốc %s.', $order->code))
        ->and($child->requiresPaymentConfirmation())->toBeFalse();
});
