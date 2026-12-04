<?php

use App\Events\Order\OrderCreated;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use App\Support\RetailChannelConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Queue::fake();

    if (! Schema::hasColumn('order_items', 'client_filenames')) {
        Schema::table('order_items', function (Blueprint $table) {
            $table->json('client_filenames')->nullable();
        });
    }

    $cfgFile = storage_path('app/'.RetailChannelConfig::CONFIG_FILENAME);
    if (is_file($cfgFile)) {
        @unlink($cfgFile);
    }
});

afterEach(function () {
    $cfgFile = storage_path('app/'.RetailChannelConfig::CONFIG_FILENAME);
    if (is_file($cfgFile)) {
        @unlink($cfgFile);
    }
});

function createRetailTestProduct(int $basePrice = 350000): Product
{
    static $seq = 0;
    $seq++;

    $cat = ProductCategory::query()->create([
        'code' => 'AP_RETAIL_'.$seq,
        'name' => 'Ảnh Phóng',
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $cat->id,
        'face_type_id' => FaceType::query()->create(['code' => 'RF'.$seq, 'name' => '4K Bóng', 'is_active' => true])->id,
        'frame_group_id' => FrameGroup::query()->create(['code' => 'RG'.$seq, 'name' => 'Khung Nhôm', 'is_active' => true])->id,
        'frame_type_id' => FrameType::query()->create(['code' => 'RT'.$seq, 'name' => 'AL5Đ Viền Đen', 'is_active' => true])->id,
        'code' => 'AP6090_4K_'.$seq,
        'name' => 'Ảnh phóng 60x90 4K Viền Đen',
        'width_cm' => 60,
        'height_cm' => 90,
        'price' => $basePrice,
        'quantity' => 1,
        'is_active' => true,
    ]);
}

test('mac dinh kenh khach le o trang thai TAT va chan toan bo API catalog, upload, dat don (Fail-Closed 403)', function () {
    expect(RetailChannelConfig::isEnabled())->toBeFalse();

    $this->getJson('/api/v1/retail/config')
        ->assertOk()
        ->assertJsonPath('result.enabled', false);

    $this->getJson('/api/v1/retail/catalog')
        ->assertStatus(403);

    $fakeImg = UploadedFile::fake()->image('photo.jpg', 600, 900);
    $this->postJson('/api/v1/retail/upload', ['file' => $fakeImg])
        ->assertStatus(403);

    $product = createRetailTestProduct(350000);
    $this->postJson('/api/v1/retail/orders', [
        'customer_name' => 'Nguyễn Minh Anh',
        'customer_phone' => '0988123456',
        'address_line' => 'Số 125 Cầu Giấy, Hà Nội',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 1,
                'images' => ['/storage/guest/orders/photo.jpg'],
            ],
        ],
    ])->assertStatus(403);
});

test('chi super-admin moi duoc bat tat kenh khach le, chinh % gia le va upload thay doi ma QR moi', function () {
    $normalCustomer = User::query()->create([
        'name' => 'Khách Thường',
        'username' => 'cust_'.uniqid(),
        'email' => 'cust_'.uniqid().'@example.com',
        'phone' => '0911222333',
        'password' => Hash::make('secret123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
    ]);

    $this->actingAs($normalCustomer, 'sanctum')
        ->postJson('/api/v1/admin/mobile-ops/retail-channel', ['enabled' => true])
        ->assertStatus(403);

    $superAdmin = User::query()->create([
        'name' => 'Super Admin',
        'username' => 'retail_admin_'.uniqid(),
        'email' => 'retail_'.uniqid().'@example.test',
        'phone' => '0900000466',
        'password' => Hash::make('secret123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'role' => User::ROLE_SUPER_ADMIN,
    ]);
    $superRole = Role::query()->firstOrCreate(
        ['name' => 'super-admin'],
        ['display_name' => 'Super Admin', 'description' => 'Super Admin']
    );
    $superAdmin->roles()->sync([$superRole->id]);

    // Tạo ảnh PNG 2x2 hợp lệ dạng base64
    $im = imagecreatetruecolor(4, 4);
    ob_start();
    imagepng($im);
    $pngBytes = ob_get_clean();
    imagedestroy($im);
    $base64Qr = 'data:image/png;base64,'.base64_encode((string) $pngBytes);

    $resp = $this->actingAs($superAdmin, 'sanctum')
        ->postJson('/api/v1/admin/mobile-ops/retail-channel', [
            'enabled' => true,
            'price_adjustment_percent' => 20,
            'qr_image_base64' => $base64Qr,
        ])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.config.enabled', true);

    $qrUrl = $resp->json('result.config.qr_image_url');
    expect($qrUrl)->toStartWith('/storage/admin/retail_qr/retail_qr_');

    // Khi upload mã QR mới lần 2, file QR cũ tự động bị xóa để không chiếm ổ cứng VPS
    $resp2 = $this->actingAs($superAdmin, 'sanctum')
        ->postJson('/api/v1/admin/mobile-ops/retail-channel', [
            'qr_image_base64' => $base64Qr,
        ])
        ->assertOk();

    $qrUrl2 = $resp2->json('result.config.qr_image_url');
    expect($qrUrl2)->not->toBe($qrUrl);
    expect(Storage::disk('public')->files(RetailChannelConfig::QR_STORAGE_DIR))->toHaveCount(1);
});

test('khi bat kenh khach le: cho phep upload anh, ap dung +/- % gia le, bat buoc chuyen khoan truoc khi in va chong do don IDOR', function () {
    RetailChannelConfig::save([
        'enabled' => true,
        'price_adjustment_percent' => 20,
        'qr_image_url' => '/storage/admin/retail_qr/custom_qr.png',
    ], 'Super-Admin');

    $product = createRetailTestProduct(350000);

    // 1. Chặn tải file .php độc hại hoặc không phải ảnh thật
    $maliciousFile = UploadedFile::fake()->create('shell.php', 10, 'application/x-php');
    $this->postJson('/api/v1/retail/upload', ['file' => $maliciousFile])
        ->assertStatus(422);

    // 2. Upload ảnh hợp lệ
    $fakeImg = UploadedFile::fake()->image('anh_cuoi.jpg', 800, 1200);
    $uploadResp = $this->postJson('/api/v1/retail/upload', ['file' => $fakeImg])
        ->assertOk()
        ->assertJsonPath('status', true);

    $uploadedPath = (string) $uploadResp->json('result');
    expect($uploadedPath)->toStartWith('/storage/guest/orders/');

    // 3. Tạo đơn hàng khách lẻ
    $orderResp = $this->postJson('/api/v1/retail/orders', [
        'customer_name' => 'Nguyễn Minh Anh',
        'customer_phone' => '0988123456',
        'province' => 'Hà Nội',
        'address_line' => 'Số 125 Cầu Giấy, Phường Quan Hoa',
        'notes' => 'Bọc kỹ giúp mình',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 1,
                'orientation' => 'portrait',
                'images' => [$uploadedPath],
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('status', true);

    $orderCode = (string) $orderResp->json('result.code');
    expect($orderCode)->not->toBeEmpty();

    // Kiểm tra giá đã tăng +20% (350.000 * 1.2 = 420.000)
    expect($orderResp->json('result.total_amount'))->toBe(420000);
    // Kiểm tra bắt buộc chuyển khoản trước khi sản xuất (không ship COD)
    expect($orderResp->json('result.payment_required_before_production'))->toBeTrue();
    expect($orderResp->json('result.payment_confirmed'))->toBeFalse();
    // Kiểm tra trả về đúng mã QR Super-Admin đã upload
    expect($orderResp->json('result.payment_qr.custom_qr_image_url'))->toBe('/storage/admin/retail_qr/custom_qr.png');

    $dbOrder = Order::query()->where('code', $orderCode)->first();
    expect($dbOrder)->not->toBeNull();
    expect((bool) $dbOrder->payment_required_before_production)->toBeTrue();
    expect((bool) $dbOrder->user->is_walk_in)->toBeTrue();

    // 3. Tra cứu đơn: Đúng Mã đơn + Đúng SĐT -> OK
    $this->getJson("/api/v1/retail/orders/track?code={$orderCode}&phone=0988123456")
        ->assertOk()
        ->assertJsonPath('result.code', $orderCode);

    // 4. Chống IDOR: Đúng Mã đơn nhưng Sai SĐT -> 404
    $this->getJson("/api/v1/retail/orders/track?code={$orderCode}&phone=0900999888")
        ->assertStatus(404);
});

test('API-20: don khach le da bi giu cho thanh toan NGAY khi OrderCreated ban ra (truoc khi job xu ly AI duoc xep)', function () {
    RetailChannelConfig::save(['enabled' => true, 'price_adjustment_percent' => 0], 'Super-Admin');
    $product = createRetailTestProduct(350000);
    $uploadedPath = (string) $this->postJson('/api/v1/retail/upload', [
        'file' => UploadedFile::fake()->image('anh.jpg', 800, 1200),
    ])->assertOk()->json('result');

    // The race only exists when the phone belongs to a regular shop account whose own
    // policy does not hold orders (a walk-in account always gets payment_before_production).
    User::query()->create([
        'name' => 'Shop thường',
        'username' => 'shop_'.uniqid(),
        'email' => 'shop_'.uniqid().'@example.com',
        'phone' => '0988123456',
        'password' => Hash::make('secret123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
    ]);

    $holdWhenCreated = null;
    Event::listen(OrderCreated::class, function ($event) use (&$holdWhenCreated) {
        $holdWhenCreated = (bool) $event->order->payment_required_before_production;
    });

    $this->postJson('/api/v1/retail/orders', [
        'customer_name' => 'Nguyễn Minh Anh',
        'customer_phone' => '0988123456',
        'address_line' => 'Số 125 Cầu Giấy',
        'items' => [['product_id' => $product->id, 'quantity' => 1, 'orientation' => 'portrait', 'images' => [$uploadedPath]]],
    ])->assertOk()->assertJsonPath('status', true);

    expect($holdWhenCreated)->toBeTrue();
});
