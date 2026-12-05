<?php

use App\Jobs\SyncOrderToAccountantJob;
use App\Models\CustomerProductDiscount;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Order\OrderCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Chốt nghiệp vụ 2026-08-17: chiết khấu khách–sản phẩm ăn CẢ phụ thu ảnh vượt, và với
 * kiểu `fixed` thì đơn vị là **mỗi ảnh in ra** chứ không phải mỗi bộ.
 *
 * Trước đó chiết khấu chỉ ăn vào tiền một bộ. Với các mã kèm 1 ảnh/bộ (`B15214KNK3A`:
 * 40.000đ/ảnh, ảnh vượt cũng 40.000đ) thì gần như toàn bộ tiền đơn nằm ở phần "ảnh vượt",
 * nên chiết khấu 8.300đ chỉ giảm đúng 8.300đ trên đơn 480.000đ — nhìn như không chạy.
 *
 * Hai bất biến phải giữ nguyên sau khi đổi công thức:
 *  1. Tiền hàng và phụ thu bị kẹp RIÊNG từng phần, nên cả dòng sản phẩm lẫn từng dòng
 *     `PHU_THU_ANH` gửi sang kế toán đều không bao giờ âm.
 *  2. BẤT BIẾN VÀNG sum(items[].line_total) === order.total_amount.
 */
function discountPricingCustomer(string $suffix = ''): User
{
    return User::forceCreate([
        'name' => 'Khách CK Ảnh Vượt'.$suffix,
        'username' => 'kh-ck-av'.$suffix,
        'email' => 'kh-ck-av'.$suffix.'@example.com',
        'phone' => '09011122'.$suffix,
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function discountPricingProduct(array $overrides = []): Product
{
    $category = ProductCategory::query()->firstOrCreate(
        ['code' => 'AP'],
        ['name' => 'Ảnh Phóng', 'is_active' => true]
    );
    $faceType = FaceType::query()->firstOrCreate(['code' => '4K'], ['name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->firstOrCreate(['code' => 'KV'], ['name' => 'Không Viền', 'is_active' => true]);
    $frameType = FrameType::query()->firstOrCreate(['code' => 'VN'], ['name' => 'Viền nhựa', 'is_active' => true]);

    return Product::query()->create(array_merge([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'B15214KNK3A',
        'name' => 'B15214KNK3A',
        'width_cm' => 15,
        'height_cm' => 21,
        'price' => 40000,
        'quantity' => 1,
        'extra_image_price' => 40000,
        'is_active' => true,
    ], $overrides));
}

function resolveSinglePricedItem(User $customer, Product $product, int $packageQuantity, int $imageCount): array
{
    $images = collect(range(1, $imageCount))
        ->map(fn (int $number): string => '/storage/uploads/anh-'.$number.'.jpg')
        ->all();

    return app(OrderCreationService::class)->resolveOrderItemsForPricing([
        [
            'product_id' => $product->id,
            'quantity' => $packageQuantity,
            'images' => $images,
        ],
    ], $customer)[0];
}

it('giảm tiền mặt trên MỖI ảnh in ra, gồm cả ảnh vượt', function () {
    $customer = discountPricingCustomer('-a');
    $product = discountPricingProduct();

    CustomerProductDiscount::query()->create([
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 8300,
    ]);

    // 1 bộ (kèm 1 ảnh) + 11 ảnh vượt = 12 ảnh in ra, giá gộp 12 × 40.000 = 480.000.
    $resolved = resolveSinglePricedItem($customer, $product, 1, 12);

    expect($resolved['extra_quantity'])->toBe(11)
        // 8.300 × 12 ảnh, KHÔNG phải 8.300 × 1 bộ như công thức cũ.
        ->and($resolved['resolved_discount_amount'])->toBe(99600)
        ->and($resolved['resolved_line_total'])->toBe(380400);

    // Phần chiết khấu ăn vào phụ thu phải được ghi lại theo từng cỡ, nếu không
    // SyncOrderToAccountantJob không có cách nào tách dòng cho đúng.
    expect($resolved['resolved_display_size_breakdown'][0]['extra_discount_total'])->toBe(91300);
});

it('nhân số ảnh KÈM trong bộ chứ không phải số bộ', function () {
    $customer = discountPricingCustomer('-b');
    // Sản phẩm 200.000đ kèm 5 ảnh/bộ; ảnh vượt 30.000đ.
    $product = discountPricingProduct([
        'code' => 'AP5ANH',
        'name' => 'AP5ANH',
        'price' => 200000,
        'quantity' => 5,
        'extra_image_price' => 30000,
    ]);

    CustomerProductDiscount::query()->create([
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 8300,
    ]);

    // 1 bộ (5 ảnh kèm) + 2 ảnh vượt = 7 ảnh in ra.
    $resolved = resolveSinglePricedItem($customer, $product, 1, 7);

    expect($resolved['extra_quantity'])->toBe(2)
        ->and($resolved['resolved_discount_amount'])->toBe(8300 * 7)
        ->and($resolved['resolved_line_total'])->toBe(200000 + 2 * 30000 - 8300 * 7);
});

it('không bao giờ để chiết khấu vượt quá tiền hàng hay tiền phụ thu', function () {
    $customer = discountPricingCustomer('-c');
    $product = discountPricingProduct([
        'code' => 'AP-RE',
        'name' => 'AP-RE',
        'price' => 10000,
        'quantity' => 1,
        'extra_image_price' => 5000,
    ]);

    // Chiết khấu 500.000đ/ảnh trên sản phẩm 10.000đ — cấu hình vô lý, hệ thống phải
    // kẹp lại chứ không được đẻ ra dòng âm khiến đơn biến mất khỏi sổ kế toán.
    CustomerProductDiscount::query()->create([
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 500000,
    ]);

    // "Ảnh Phóng" là chuyên mục copy-based: 2 bản chỉ cần upload 1 set, nên 6 ảnh
    // upload = 1 ảnh kèm + 5 ẢNH vượt — nhưng mỗi ảnh vượt vẫn phải in đủ 2 bản, nên
    // `extra_quantity` là 10 BẢN (luật khách chốt 2026-09-03, xem
    // `CopyBasedCopiesPricingTest`). Tổng vẫn khớp: 2 bản kèm + 10 bản vượt = 6 × 2.
    $resolved = resolveSinglePricedItem($customer, $product, 2, 6);

    // Tiền hàng 2 × 10.000 = 20.000, phụ thu 10 × 5.000 = 50.000. Chiết khấu bị kẹp
    // riêng từng phần về đúng 20.000 + 50.000 chứ không tràn qua nhau.
    expect($resolved['extra_quantity'])->toBe(10)
        ->and($resolved['resolved_discount_amount'])->toBe(70000)
        ->and($resolved['resolved_line_total'])->toBe(0)
        ->and($resolved['resolved_display_size_breakdown'][0]['extra_discount_total'])->toBe(50000);
});

it('nhân đủ số bản in ở chuyên mục copy-based dù chỉ upload một set ảnh', function () {
    $customer = discountPricingCustomer('-g');
    // Ảnh Phóng 100.000đ/bộ, kèm 1 ảnh — đặt 3 bộ là in 3 bản từ cùng 1 ảnh upload.
    $product = discountPricingProduct([
        'code' => 'AP-COPY',
        'name' => 'AP-COPY',
        'price' => 100000,
        'quantity' => 1,
        'extra_image_price' => 100000,
    ]);

    CustomerProductDiscount::query()->create([
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 8300,
    ]);

    $resolved = resolveSinglePricedItem($customer, $product, 3, 1);

    // 3 bản in ra → giảm 8.300 × 3. Nếu lấy nhầm "số ảnh phải upload" (= 1) thì chỉ
    // giảm 8.300 và khách bị thiệt đúng 2 bản.
    expect($resolved['extra_quantity'])->toBe(0)
        ->and($resolved['resolved_discount_amount'])->toBe(24900)
        ->and($resolved['resolved_line_total'])->toBe(300000 - 24900);
});

it('chiết khấu phần trăm ăn cả phụ thu ảnh vượt', function () {
    $customer = discountPricingCustomer('-d');
    $product = discountPricingProduct(['code' => 'AP-PCT', 'name' => 'AP-PCT']);

    CustomerProductDiscount::query()->create([
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'discount_type' => CustomerProductDiscount::TYPE_PERCENT,
        'discount_value' => 10,
    ]);

    $resolved = resolveSinglePricedItem($customer, $product, 1, 12);

    // 10% của 40.000 tiền hàng + 10% của 440.000 phụ thu.
    expect($resolved['resolved_discount_amount'])->toBe(4000 + 44000)
        ->and($resolved['resolved_line_total'])->toBe(480000 - 48000);
});

it('tách dòng gửi kế toán theo số RÒNG và giữ bất biến vàng', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');
    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response(['status' => true], 200),
    ]);

    $customer = discountPricingCustomer('-e');

    $order = Order::forceCreate([
        'user_id' => $customer->id,
        'code' => 'CK-AN-PHU-THU',
        'total_amount' => 380400,
        'status' => Order::STATUS_PRODUCED,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'B15214KNK3A',
        'product_name' => 'B15214KNK3A',
        'quantity' => 1,
        'base_price' => 40000,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 8300,
        'discount_amount' => 99600,
        'extra_quantity' => 11,
        'extra_image_price' => 40000,
        'line_total' => 380400,
        'display_size_breakdown' => [[
            'width_cm' => 15,
            'height_cm' => 21,
            'extra_quantity' => 11,
            'extra_image_price' => 40000,
            'extra_price_total' => 440000,
            'extra_discount_total' => 91300,
        ]],
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $data = $request->data();

        // Doanh thu chia đúng: sản phẩm 40.000 − 8.300, phụ thu 440.000 − 91.300.
        // Công thức cũ (trừ phụ thu GỘP) sẽ cho ra 0 và 380.400 — tổng vẫn đúng nên
        // không phép kiểm nào bắt được, chỉ có tỉ lệ doanh thu sai im lặng.
        expect($data['items'][0]['line_total'])->toBe(31700)
            ->and($data['items'][0]['discount_amount'])->toBe(8300)
            ->and($data['items'][1]['product_code'])->toBe('PHU_THU_ANH')
            ->and($data['items'][1]['line_total'])->toBe(348700)
            ->and($data['items'][1]['discount_amount'])->toBe(91300);

        foreach ($data['items'] as $line) {
            expect($line['line_total'])->toBeGreaterThanOrEqual(0);
        }

        expect(array_sum(array_column($data['items'], 'line_total')))
            ->toBe((int) $data['order']['total_amount'], 'BẤT BIẾN VÀNG vỡ.');

        return true;
    });
});

it('giữ nguyên cách tách dòng cho đơn cũ chưa có extra_discount_total', function () {
    // Chống hồi quy: đơn tạo TRƯỚC 2026-08-17 không có khoá mới trong breakdown,
    // phải chạy y hệt công thức cũ chứ không được coi phụ thu là đã giảm giá.
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');
    Http::fake([
        'http://accountant.example.test/api/order-sync' => Http::response(['status' => true], 200),
    ]);

    $customer = discountPricingCustomer('-f');

    $order = Order::forceCreate([
        'user_id' => $customer->id,
        'code' => 'DON-CU-KHONG-CK',
        'total_amount' => 480000,
        'status' => Order::STATUS_PRODUCED,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'B15214KNK3A',
        'product_name' => 'B15214KNK3A',
        'quantity' => 1,
        'base_price' => 40000,
        'extra_quantity' => 11,
        'extra_image_price' => 40000,
        'line_total' => 480000,
        'display_size_breakdown' => [[
            'width_cm' => 15,
            'height_cm' => 21,
            'extra_quantity' => 11,
            'extra_image_price' => 40000,
            'extra_price_total' => 440000,
        ]],
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $data = $request->data();

        expect($data['items'][0]['line_total'])->toBe(40000)
            ->and($data['items'][1]['line_total'])->toBe(440000);

        return true;
    });
});

it('KHÔNG trả chiết khấu cho nhân viên; chủ shop vẫn đọc được', function () {
    $owner = discountPricingCustomer('-h');
    $product = discountPricingProduct(['code' => 'AP-ME', 'name' => 'AP-ME']);

    CustomerProductDiscount::query()->create([
        'user_id' => $owner->id,
        'product_id' => $product->id,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 8300,
    ]);

    // ⚠️ ĐẢO LUẬT ngày 2026-09-05 (khách chốt): nhân viên của cửa hàng KHÔNG được xem
    // giá/chiết khấu nữa. Trước đây endpoint này cố ý trả chiết khấu CỦA CHỦ SHOP để số
    // tạm tính của nhân viên khớp số backend thu; nay giao diện nhân viên ẩn sạch tạm
    // tính nên không còn gì để khớp, mà trả thật thì chỉ cần mở tab Network là đọc được
    // bảng giá của chủ shop. Tiền vẫn được backend tính và lưu y như cũ.
    $staff = User::forceCreate([
        'name' => 'Nhân viên shop',
        'username' => 'nv-shop',
        'email' => 'nv-shop@example.com',
        'password' => bcrypt('password'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'parent_user_id' => $owner->id,
    ]);

    Sanctum::actingAs($staff);
    $this->getJson('/api/v1/user/product-discounts')
        ->assertOk()
        ->assertJsonPath('result', []);

    // Chủ shop thì vẫn đọc được đầy đủ.
    Sanctum::actingAs($owner);
    $this->getJson('/api/v1/user/product-discounts')
        ->assertOk()
        ->assertJsonPath('result.0.product_id', $product->id)
        ->assertJsonPath('result.0.discount_type', CustomerProductDiscount::TYPE_FIXED)
        ->assertJsonPath('result.0.discount_value', 8300);
});

/**
 * Khách sửa ảnh trong cửa sổ 20' làm `extra_quantity` đổi ⇒ chiết khấu đổi theo (vì từ
 * 2026-08-17 nó ăn cả phụ thu ảnh vượt). `updateItems()` ghi lại `line_total` và
 * `display_size_breakdown` nhưng từng BỎ SÓT `discount_amount`.
 *
 * Hậu quả không nằm ở tổng tiền (vẫn đúng) mà ở sổ kế toán: kế toán suy ngược
 * `other_charge = amount − (số lượng × giá − discount_amount)`, nên `discount_amount` chai
 * cứng làm cột "Phụ thu khác" ra số ÂM và báo cáo chiết khấu bị hụt.
 */
it('cập nhật lại discount_amount khi khách sửa ảnh trong cửa sổ sửa đơn', function () {
    Bus::fake();
    Storage::fake('public');

    $customer = discountPricingCustomer('-sua-don');
    foreach (range(1, 12) as $number) {
        Storage::disk('public')->put($customer->draftFolder()."/uploads/ck-{$number}.jpg", "img-{$number}");
    }

    $product = discountPricingProduct(['code' => 'AP-SUA', 'name' => 'AP-SUA']);

    CustomerProductDiscount::query()->create([
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 8300,
    ]);

    Sanctum::actingAs($customer);

    $urls = static fn (int $count): array => collect(range(1, $count))
        ->map(static fn (int $n): string => "/storage/{$customer->draftFolder()}/uploads/ck-{$n}.jpg")
        ->all();

    $created = $this->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Nguoi nhan',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'A & B',
        'bride_name' => 'B',
        'groom_name' => 'A',
        'items' => [['product_id' => $product->id, 'quantity' => 1, 'images' => $urls(4)]],
    ]);

    $created->assertOk()->assertJsonPath('status', true);
    $order = Order::query()->findOrFail($created->json('result.id'));
    $item = $order->items()->firstOrFail();

    // 1 bộ (kèm 1 ảnh) + 3 ảnh vượt = 4 ảnh in ra ⇒ 8.300 × 4.
    expect($item->discount_amount)->toBe(8300 * 4);

    // Khách thêm ảnh: 12 ảnh in ra ⇒ chiết khấu phải nhảy lên 8.300 × 12. Giữ 4 ảnh ĐÃ nằm
    // trong đơn (ảnh nháp gốc đã bị dọn lúc tạo đơn) và thêm 8 ảnh nháp mới — đúng như app khách.
    $this->putJson("/api/v1/user/orders/{$order->id}/items", [
        'items' => [['id' => $item->id, 'images' => [...$item->images, ...array_slice($urls(12), 4)]]],
    ])->assertOk()->assertJsonPath('status', true);

    $item->refresh();

    expect($item->extra_quantity)->toBe(11)
        ->and($item->discount_amount)->toBe(
            8300 * 12,
            'discount_amount bị kẹt ở số cũ — kế toán sẽ suy ra "Phụ thu khác" ÂM.'
        );

    // Bất biến của chính dòng hàng: tiền gộp trừ chiết khấu đúng bằng line_total.
    expect(12 * 40000 - $item->discount_amount)->toBe((int) $item->line_total);
});

it('khai đủ chiết khấu sang kế toán kể cả khi một cỡ bị giảm hết phụ thu', function () {
    Config::set('services.accountant_sync.enabled', true);
    Config::set('services.accountant_sync.endpoint', 'http://accountant.example.test/api/order-sync');
    Config::set('services.accountant_sync.token', 'test-token');
    Http::fake(['http://accountant.example.test/api/order-sync' => Http::response(['status' => true], 200)]);

    $customer = discountPricingCustomer('-khai-du');

    // Cỡ 2 bị chiết khấu ăn HẾT phụ thu ⇒ không phát ra dòng PHU_THU_ANH cho nó,
    // nên phần chiết khấu đó phải ở lại dòng sản phẩm chứ không được biến mất.
    $order = Order::forceCreate([
        'user_id' => $customer->id,
        'code' => 'CK-KHAI-DU',
        'total_amount' => 100000,
        'status' => Order::STATUS_PRODUCED,
        'accountant_synced_at' => null,
    ]);

    OrderItem::forceCreate([
        'order_id' => $order->id,
        'product_code' => 'BKTC-KHAI-DU',
        'product_name' => 'BKTC-KHAI-DU',
        'quantity' => 1,
        'base_price' => 100000,
        'discount_type' => CustomerProductDiscount::TYPE_FIXED,
        'discount_value' => 25000,
        'discount_amount' => 75000,
        'line_total' => 100000,
        'display_size_breakdown' => [
            ['width_cm' => 15, 'height_cm' => 21, 'extra_quantity' => 2, 'extra_image_price' => 50000, 'extra_price_total' => 100000, 'extra_discount_total' => 50000],
            ['width_cm' => 20, 'height_cm' => 30, 'extra_quantity' => 1, 'extra_image_price' => 25000, 'extra_price_total' => 25000, 'extra_discount_total' => 25000],
        ],
        'images' => [],
    ]);

    (new SyncOrderToAccountantJob($order->id))->handle();

    Http::assertSent(function ($request) {
        $data = $request->data();

        $khaiBao = array_sum(array_column($data['items'], 'discount_amount'));

        expect($khaiBao)->toBe(
            75000,
            'Tổng chiết khấu khai sang kế toán phải đúng bằng order_items.discount_amount.'
        );

        expect(array_sum(array_column($data['items'], 'line_total')))
            ->toBe((int) $data['order']['total_amount'], 'BẤT BIẾN VÀNG vỡ.');

        return true;
    });
});
