<?php

use App\Events\Order\OrderSplit;
use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Tách đơn SAU KHI đã lên sổ kế toán — khuyết tật #2: ghi doanh thu hai lần.
 *
 * Phương án đã chốt: "một đơn gốc = một SO = một HD". Tách đơn là việc chia lô
 * sản xuất/giao hàng của xưởng, KHÔNG phải nghiệp vụ kế toán. Đơn con thừa hưởng
 * chứng từ của đơn gốc (`accountant_covered_by_order_id`) thay vì sinh SO thứ hai.
 *
 * File này chỉ kiểm nhánh KẾ TOÁN + PHỤ PHÍ GẤP; hành vi tách cơ bản (items, QR,
 * status log, validate) nằm ở OrderSplitTest.php.
 */
const SPLIT_ACC_SYNC_ENDPOINT = 'http://accountant.example.test/api/order-sync';

const SPLIT_ACC_INVOICE_ENDPOINT = 'http://accountant.example.test/api/order-invoice';

function createSplitAccAdmin(): User
{
    return User::query()->create([
        'name' => 'Admin Split Acc',
        'username' => 'admin-split-acc-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0903000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);
}

function createSplitAccCustomer(int $rushLimit = 5): User
{
    return User::query()->create([
        'name' => 'Split Acc Customer',
        'username' => 'split-acc-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0904000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'rush_limit' => $rushLimit,
    ]);
}

/**
 * Đơn với các dòng hàng cho sẵn, phụ phí gấp cho sẵn.
 *
 * `$lineTotals` là tiền hàng từng dòng; `total_amount` = Σ line_total + phụ phí,
 * đúng BẤT BIẾN VÀNG mà mọi bước sau phải giữ.
 *
 * @param  array<int, int>  $lineTotals
 */
function createSplitAccOrder(
    User $owner,
    array $lineTotals,
    int $rushSurcharge = 0,
    bool $synced = true,
    string $status = Order::STATUS_PRODUCED,
): Order {
    $order = Order::query()->create([
        'code' => 'SPA'.fake()->unique()->numerify('########'),
        'user_id' => $owner->id,
        'status' => $status,
        'sort_order' => 1,
        'payment_status' => 'unpaid',
        'total_amount' => 0,
        'customer_name' => $owner->name,
        'customer_phone' => $owner->phone,
        'shop_name' => 'Shop Test',
        'delivery_name' => 'Khách giao hàng',
        'delivery_phone' => '0901111111',
        'delivery_address' => '123 Test Street',
        'rush' => $rushSurcharge > 0,
        'rush_surcharge' => $rushSurcharge,
        'color_test' => false,
        'split_delivery' => false,
        'accountant_synced_at' => $synced ? now() : null,
    ]);

    foreach ($lineTotals as $index => $lineTotal) {
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_code' => 'SKU-SPA-'.($index + 1),
            'product_name' => 'Sản phẩm test '.($index + 1),
            'width_cm' => 20,
            'height_cm' => 30,
            'base_price' => $lineTotal,
            'quantity' => 1,
            'included_quantity' => 1,
            'uploaded_quantity' => 1,
            'extra_quantity' => 0,
            'extra_image_price' => 0,
            'line_total' => $lineTotal,
            'status' => $status,
            'has_stand' => false,
            'stand_price' => 0,
            'box_price' => 0,
            'images' => [],
        ]);
    }

    $order->total_amount = array_sum($lineTotals) + $rushSurcharge;
    $order->save();

    return $order->fresh();
}

/**
 * BẤT BIẾN VÀNG: Σ line_total + rush_surcharge === total_amount.
 */
function expectGoldenInvariant(Order $order): void
{
    $subtotal = (int) OrderItem::query()->where('order_id', $order->id)->sum('line_total');

    expect((int) $order->total_amount)
        ->toBe($subtotal + (int) $order->rush_surcharge, "Bất biến vàng vỡ ở đơn {$order->code}");
}

function splitOrderAs(User $admin, Order $order, array $itemIds, array $extra = []): TestResponse
{
    Sanctum::actingAs($admin);

    return test()->postJson("/api/v1/admin/orders/{$order->id}/split", array_merge([
        'order_item_ids' => $itemIds,
    ], $extra))->assertJsonPath('status', true);
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Phụ phí đơn gấp phải được BẢO TOÀN
// ─────────────────────────────────────────────────────────────────────────────

it('chia lại phụ phí gấp theo tỉ lệ tiền hàng — tổng phải thu KHÔNG đổi', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    // Tiền hàng 1.000.000 (300k + 700k), phụ phí gấp 10% = 100.000 → tổng 1.100.000
    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 100000);
    $items = $order->items()->orderBy('id')->get();

    expect((int) $order->total_amount)->toBe(1100000);

    $response = splitOrderAs($admin, $order, [$items[0]->id])->assertOk();

    $parent = $order->fresh();
    $child = Order::findOrFail($response->json('result.child.id'));

    // Con giữ dòng 300k → phụ phí 30.000; cha giữ 700k → phụ phí 70.000.
    expect((int) $child->rush_surcharge)->toBe(30000)
        ->and((int) $child->total_amount)->toBe(330000)
        ->and((int) $parent->rush_surcharge)->toBe(70000)
        ->and((int) $parent->total_amount)->toBe(770000);

    // ================= BẤT BIẾN VÀNG =================
    expectGoldenInvariant($parent);
    expectGoldenInvariant($child);

    // Tổng phải thu của khách KHÔNG đổi sau khi tách.
    expect((int) $parent->total_amount + (int) $child->total_amount)->toBe(1100000)
        ->and((int) $parent->rush_surcharge + (int) $child->rush_surcharge)->toBe(100000);
    // =================================================
});

it('bảo toàn tổng ngay cả khi phụ phí chia ra bị lẻ (dồn phần dư về đơn cha)', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    // 296.665 + 33.335 = 330.000 tiền hàng; phụ phí 33.000.
    // Con giữ 33.335 → round(3.333,5) = 3.334 (làm tròn LÊN) → cha còn 29.666.
    $order = createSplitAccOrder($owner, [33335, 296665], rushSurcharge: 33000);
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id])->assertOk();

    $parent = $order->fresh();
    $child = Order::findOrFail($response->json('result.child.id'));

    expect((int) $child->rush_surcharge)->toBe(3334)
        ->and((int) $parent->rush_surcharge)->toBe(29666);

    expectGoldenInvariant($parent);
    expectGoldenInvariant($child);

    expect((int) $parent->rush_surcharge + (int) $child->rush_surcharge)->toBe(33000)
        ->and((int) $parent->total_amount + (int) $child->total_amount)->toBe(363000);
});

it('KHÔNG phát sinh phụ phí ở đâu cả khi tách đơn không gấp', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 0);
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id])->assertOk();

    $parent = $order->fresh();
    $child = Order::findOrFail($response->json('result.child.id'));

    expect((int) $parent->rush_surcharge)->toBe(0)
        ->and((int) $child->rush_surcharge)->toBe(0)
        ->and((int) $parent->total_amount)->toBe(700000)
        ->and((int) $child->total_amount)->toBe(300000);

    expectGoldenInvariant($parent);
    expectGoldenInvariant($child);
});

it('KHÔNG tự đẻ phụ phí khi admin tick mark_rush lúc tách — tách là thao tác nội bộ', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    // rush_limit = 0 → nếu code lỡ tính lại phụ phí theo hạn mức thì sẽ thu tiền.
    $owner = createSplitAccCustomer(rushLimit: 0);

    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 0);
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id], ['mark_rush' => true])->assertOk();

    $child = Order::findOrFail($response->json('result.child.id'));

    expect((bool) $child->rush)->toBeTrue()          // ưu tiên xưởng: có
        ->and((int) $child->rush_surcharge)->toBe(0) // thu thêm tiền: không
        ->and((int) $child->total_amount)->toBe(300000);

    expectGoldenInvariant($order->fresh());
    expectGoldenInvariant($child);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Suất gấp miễn phí của khách KHÔNG bị đốt vì tách đơn
// ─────────────────────────────────────────────────────────────────────────────

it('không đốt suất gấp miễn phí của khách: đơn con do tách không bị đếm', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer(rushLimit: 5);

    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 0);
    $order->forceFill(['rush' => true])->save();

    expect($owner->fresh()->rushUsedThisMonth())->toBe(1);

    $items = $order->items()->orderBy('id')->get();
    $response = splitOrderAs($admin, $order, [$items[0]->id])->assertOk();

    $child = Order::findOrFail($response->json('result.child.id'));

    // Đơn con MANG cờ rush (xưởng cần ưu tiên) nhưng không được tính vào hạn mức:
    // khách chỉ đặt MỘT đơn gấp, việc xưởng chia lô không phải lỗi của khách.
    expect((bool) $child->rush)->toBeTrue()
        ->and($child->parent_order_id)->toBe($order->id)
        ->and($owner->fresh()->rushUsedThisMonth())->toBe(1)
        ->and($owner->fresh()->remaining_rush)->toBe(4);
});

it('tách 3 lần vẫn chỉ đốt 1 suất gấp', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer(rushLimit: 5);

    $order = createSplitAccOrder($owner, [100000, 100000, 100000, 100000], rushSurcharge: 0);
    $order->forceFill(['rush' => true])->save();

    $items = $order->items()->orderBy('id')->get();

    foreach ([0, 1, 2] as $index) {
        splitOrderAs($admin, $order->fresh(), [$items[$index]->id])->assertOk();
    }

    expect(Order::query()->where('user_id', $owner->id)->count())->toBe(4)
        ->and($owner->fresh()->rushUsedThisMonth())->toBe(1);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. DOANH THU KHÔNG ĐƯỢC GHI HAI LẦN — mục tiêu chính
// ─────────────────────────────────────────────────────────────────────────────

it('đơn ĐÃ lên sổ: tách xong KHÔNG bắn sync, đơn con mang cờ chứng từ về đơn gốc', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 100000, synced: true);
    $syncedAt = $order->accountant_synced_at;
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id])->assertOk();

    $parent = $order->fresh();
    $child = Order::findOrFail($response->json('result.child.id'));

    // Không đơn nào được sync lại: SO của đơn gốc đã bao trọn cả hai.
    Bus::assertNotDispatched(SyncOrderToAccountantJob::class);

    expect($parent->accountant_synced_at?->toDateTimeString())->toBe($syncedAt->toDateTimeString())
        ->and($child->accountant_synced_at)->toBeNull()
        ->and($child->accountantCoveredByOrderId())->toBe($parent->id)
        ->and($child->isAccountantCovered())->toBeTrue()
        ->and($parent->isAccountantCovered())->toBeFalse();

    // FE tra ngược được về đơn gốc.
    expect($response->json('result.child.accountant_covered_by_order_id'))->toBe($parent->id);
});

it('DOANH THU KHÔNG GHI 2 LẦN: đơn con đạt checked cũng không tạo SO thứ hai', function () {
    Event::fake([OrderSplit::class]);
    Bus::fake([ComposeOrderImagesJob::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 100000, synced: true);
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id])->assertOk();
    $child = Order::findOrFail($response->json('result.child.id'));

    // Bật sync THẬT (chỉ chặn ở tầng HTTP) rồi chạy đúng job mà listener
    // SyncCheckedOrder sẽ chạy khi đơn con đạt `checked`.
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', SPLIT_ACC_SYNC_ENDPOINT);
    Config::set('services.accountant_sync.token', 'test-token');

    Http::fake([
        SPLIT_ACC_SYNC_ENDPOINT => Http::response(['status' => true, 'message' => 'Success'], 200),
    ]);

    $child->forceFill(['status' => Order::STATUS_PRODUCED])->save();
    (new SyncOrderToAccountantJob($child->id))->handle();

    // ================= MỤC TIÊU CHÍNH =================
    // Không một byte nào được gửi sang kế toán cho đơn con.
    Http::assertNothingSent();
    expect($child->fresh()->accountant_synced_at)->toBeNull();
    // ==================================================

    // Đơn gốc vẫn giữ nguyên chứng từ, cũng không bị đẩy lại.
    (new SyncOrderToAccountantJob($order->id))->handle();
    Http::assertNothingSent();
});

it('đơn CHƯA lên sổ: tách xong mỗi đơn tự sync SO riêng, không đơn nào bị "bao chứng từ"', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder(
        $owner,
        [300000, 700000],
        rushSurcharge: 0,
        synced: false,
        status: Order::STATUS_IN_PRODUCTION,
    );
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id])->assertOk();
    $child = Order::findOrFail($response->json('result.child.id'));

    Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 2);

    expect($order->fresh()->accountantCoveredByOrderId())->toBeNull()
        ->and($child->accountantCoveredByOrderId())->toBeNull();
});

it('payload gửi kế toán của đơn CHƯA lên sổ vẫn thoả bất biến vàng sau khi tách', function () {
    Event::fake([OrderSplit::class]);
    // HD follow-up of a successful SO is out of scope here (see tests/Pest.php).
    Bus::fake([ComposeOrderImagesJob::class, CreateAccountantInvoiceJob::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder(
        $owner,
        [300000, 700000],
        rushSurcharge: 100000,
        synced: false,
        status: Order::STATUS_IN_PRODUCTION,
    );
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id])->assertOk();
    $child = Order::findOrFail($response->json('result.child.id'));

    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', SPLIT_ACC_SYNC_ENDPOINT);
    Config::set('services.accountant_sync.token', 'test-token');

    Http::fake([
        SPLIT_ACC_SYNC_ENDPOINT => Http::response(['status' => true, 'message' => 'Success'], 200),
    ]);

    $payloads = [];
    foreach ([$order->fresh(), $child] as $target) {
        $target->forceFill(['status' => Order::STATUS_PRODUCED])->save();
        (new SyncOrderToAccountantJob($target->id))->handle();
    }

    Http::assertSent(function ($request) use (&$payloads) {
        $payloads[$request->data()['order']['code']] = $request->data();

        return true;
    });

    expect($payloads)->toHaveCount(2);

    $grandTotal = 0;
    foreach ($payloads as $code => $payload) {
        $lineSum = collect($payload['items'])->sum('line_total');

        // Dòng PHU_THU_GAP phải có mặt và tổng dòng phải bằng total_amount.
        expect($lineSum)->toBe($payload['order']['total_amount'], "Bất biến vàng vỡ ở payload {$code}");

        $grandTotal += $payload['order']['total_amount'];
    }

    // Hai SO cộng lại đúng bằng số tiền khách phải trả ban đầu — không thừa, không thiếu.
    expect($grandTotal)->toBe(1100000);
});

it('tách đệ quy: cháu trỏ về ĐƠN GỐC chứ không phải đơn cha trung gian', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder($owner, [100000, 200000, 300000, 400000], rushSurcharge: 100000);

    $items = $order->items()->orderBy('id')->get();

    $r1 = splitOrderAs($admin, $order, [$items[0]->id, $items[1]->id])->assertOk();
    $child = Order::findOrFail($r1->json('result.child.id'));

    $childItems = OrderItem::query()->where('order_id', $child->id)->orderBy('id')->get();
    $r2 = splitOrderAs($admin, $child, [$childItems[0]->id])->assertOk();
    $grandChild = Order::findOrFail($r2->json('result.child.id'));

    // Đơn cha trung gian có accountant_synced_at = NULL nhưng vẫn nằm trong chứng
    // từ của đơn gốc — nếu code chỉ xét accountant_synced_at thì cháu sẽ tự đẻ SO.
    expect($child->accountant_synced_at)->toBeNull()
        ->and($grandChild->accountantCoveredByOrderId())->toBe($order->id)
        ->and($grandChild->accountantCoveredByOrderId())->not->toBe($child->id);

    Bus::assertNotDispatched(SyncOrderToAccountantJob::class);

    // Tiền vẫn bảo toàn qua hai lần tách.
    $all = [$order->fresh(), $child->fresh(), $grandChild];
    foreach ($all as $one) {
        expectGoldenInvariant($one);
    }

    expect(array_sum(array_map(fn (Order $o) => (int) $o->total_amount, $all)))->toBe(1100000)
        ->and(array_sum(array_map(fn (Order $o) => (int) $o->rush_surcharge, $all)))->toBe(100000);
});

it('đơn con giao trước: tín hiệu tạo HD bắn theo id ĐƠN GỐC', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 0);
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id], [
        'new_status' => Order::STATUS_DELIVERING,
    ])->assertOk();
    $childId = $response->json('result.child.id');

    // The parent's SO is never re-sent. The child walks produced → delivering, so the milestone
    // listener queues its SO job; that job is a no-op for a covered child (see
    // 'DOANH THU KHÔNG GHI 2 LẦN' above) — the walk is what logs each step.
    Bus::assertNotDispatched(SyncOrderToAccountantJob::class, fn (SyncOrderToAccountantJob $job) => $job->orderId === $order->id);
    Bus::assertDispatched(
        CreateAccountantInvoiceJob::class,
        fn (CreateAccountantInvoiceJob $job) => $job->orderId === $order->id,
    );
    expect(OrderStatusLog::query()->where('order_id', $childId)->where('status', Order::STATUS_DELIVERING)->exists())->toBeTrue();
});

it('đơn ĐÃ lên sổ, đơn con ở "Đang in": bắn HD theo đơn gốc — cùng mốc AccountantSyncMilestone', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $order = createSplitAccOrder(createSplitAccCustomer(), [300000, 700000], rushSurcharge: 0, synced: true);
    $items = $order->items()->orderBy('id')->get();

    splitOrderAs(createSplitAccAdmin(), $order, [$items[0]->id], [
        'new_status' => Order::STATUS_PRINTED,
    ])->assertOk();

    Bus::assertNotDispatched(SyncOrderToAccountantJob::class);
    Bus::assertDispatched(
        CreateAccountantInvoiceJob::class,
        fn (CreateAccountantInvoiceJob $job) => $job->orderId === $order->id,
    );
});

it('job tạo HD chuyển hướng đơn con về đơn gốc thay vì tự bắn', function () {
    Event::fake([OrderSplit::class]);
    Bus::fake([ComposeOrderImagesJob::class, CreateAccountantInvoiceJob::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 0);
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id], [
        'new_status' => Order::STATUS_DELIVERING,
    ])->assertOk();
    $child = Order::findOrFail($response->json('result.child.id'));

    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.invoice_endpoint', SPLIT_ACC_INVOICE_ENDPOINT);
    Config::set('services.accountant_sync.token', 'test-token');

    Http::fake([
        SPLIT_ACC_INVOICE_ENDPOINT => Http::response(['status' => true, 'message' => 'Success'], 200),
    ]);

    (new CreateAccountantInvoiceJob($child->id))->handle();

    // Không tự gọi kế toán bằng mã đơn con...
    Http::assertNothingSent();
    // ...mà đẩy lại job theo đúng đơn đang giữ chứng từ.
    Bus::assertDispatched(
        CreateAccountantInvoiceJob::class,
        fn (CreateAccountantInvoiceJob $job) => $job->orderId === $order->id,
    );
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Nút bấm tay không được nói dối / không được ghi đè sổ
// ─────────────────────────────────────────────────────────────────────────────

it('nút "Đồng bộ Kế Toán" không clear cờ và không bắn lại khi đơn đã lên sổ', function () {
    Bus::fake();

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder($owner, [300000], rushSurcharge: 0, synced: true);
    $syncedAt = $order->accountant_synced_at;

    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', SPLIT_ACC_SYNC_ENDPOINT);

    Sanctum::actingAs($admin);
    $response = $this->postJson("/api/v1/admin/orders/{$order->id}/sync-accountant")
        ->assertOk()
        ->assertJsonPath('status', true);

    expect($response->json('message'))->toContain('đã có trên phần mềm kế toán');

    // Cờ giữ nguyên → không có cửa nào để đơn này sinh chứng từ lần hai.
    expect($order->fresh()->accountant_synced_at?->toDateTimeString())->toBe($syncedAt->toDateTimeString());
    Http::assertNothingSent();
});

it('nút "Đồng bộ Kế Toán" từ chối đơn con của một lần tách', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 0);
    $items = $order->items()->orderBy('id')->get();

    $response = splitOrderAs($admin, $order, [$items[0]->id])->assertOk();
    $childId = $response->json('result.child.id');

    Sanctum::actingAs($admin);
    $sync = $this->postJson("/api/v1/admin/orders/{$childId}/sync-accountant")
        ->assertOk()
        ->assertJsonPath('status', false);

    expect($sync->json('message'))->toContain($order->code);

    $invoice = $this->postJson("/api/v1/admin/orders/{$childId}/accountant-invoice")
        ->assertOk()
        ->assertJsonPath('status', false);

    expect($invoice->json('message'))->toContain($order->code);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Production CHƯA chạy migration: thà chặn tách còn hơn ghi sai sổ
//    (đây đúng là trạng thái của production tại thời điểm viết — cột chưa có)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Bỏ cột `accountant_covered_by_order_id` khỏi schema test + xoá cache tĩnh, mô
 * phỏng đúng database production khi chưa chạy migration.
 */
function withoutCoveredColumn(callable $callback): void
{
    $reset = static fn () => Order::forgetAccountantCoveredColumnCache();

    Schema::table('orders', function (Blueprint $table) {
        $table->dropIndex('orders_accountant_covered_idx');
        $table->dropColumn(Order::COVERED_BY_COLUMN);
    });
    $reset();
    Schema::getConnection()->getSchemaBuilder()->getColumnListing('orders');

    try {
        $callback();
    } finally {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger(Order::COVERED_BY_COLUMN)->nullable();
            $table->index(Order::COVERED_BY_COLUMN, 'orders_accountant_covered_idx');
        });
        $reset();
    }
}

it('CHẶN tách đơn đã lên sổ khi database còn thiếu cột — không ghi doanh thu 2 lần', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder($owner, [300000, 700000], rushSurcharge: 100000, synced: true);
    $items = $order->items()->orderBy('id')->get();

    withoutCoveredColumn(function () use ($admin, $order, $items) {
        expect(Order::accountantCoveredColumnExists())->toBeFalse();

        Sanctum::actingAs($admin);
        $response = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
            'order_item_ids' => [$items[0]->id],
        ])->assertStatus(422);

        expect($response->json('errors.order.0'))->toContain('accountant_covered_by_order_id');

        // Không đơn nào được sinh ra, tiền không suy suyển.
        expect(Order::query()->count())->toBe(1)
            ->and((int) $order->fresh()->total_amount)->toBe(1100000)
            ->and((int) $order->fresh()->rush_surcharge)->toBe(100000);

        Bus::assertNotDispatched(SyncOrderToAccountantJob::class);
    });
});

it('VẪN tách được đơn CHƯA lên sổ khi database còn thiếu cột', function () {
    Bus::fake();
    Event::fake([OrderSplit::class]);

    $admin = createSplitAccAdmin();
    $owner = createSplitAccCustomer();

    $order = createSplitAccOrder(
        $owner,
        [300000, 700000],
        rushSurcharge: 100000,
        synced: false,
        status: Order::STATUS_IN_PRODUCTION,
    );
    $items = $order->items()->orderBy('id')->get();

    withoutCoveredColumn(function () use ($admin, $order, $items) {
        Sanctum::actingAs($admin);
        $response = $this->postJson("/api/v1/admin/orders/{$order->id}/split", [
            'order_item_ids' => [$items[0]->id],
        ])->assertOk()->assertJsonPath('status', true);

        $child = Order::findOrFail($response->json('result.child.id'));

        // Chưa có chứng từ nào để hỏng → hành vi cũ, và phụ phí vẫn được chia đúng.
        expect((int) $child->rush_surcharge)->toBe(30000)
            ->and((int) $order->fresh()->rush_surcharge)->toBe(70000);

        expectGoldenInvariant($order->fresh());
        expectGoldenInvariant($child);

        Bus::assertDispatchedTimes(SyncOrderToAccountantJob::class, 2);
    });
});
