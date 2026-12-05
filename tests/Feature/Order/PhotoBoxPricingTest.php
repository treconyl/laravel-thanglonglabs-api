<?php

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const PHOTO_BOX_PRICE = 40000;

function createPhotoBoxUser(array $conventionData = []): User
{
    $username = empty($conventionData) ? 'photo-box-user' : 'photo-box-user-'.uniqid();
    $email = empty($conventionData) ? 'photo-box@example.com' : 'photo-box-'.uniqid().'@example.com';
    $phone = empty($conventionData) ? '0907666555' : '090'.rand(1000000, 9999999);

    $user = User::query()->create([
        'name' => 'Photo Box User',
        'username' => $username,
        'email' => $email,
        'phone' => $phone,
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    $user->wallet()->update(['balance' => 5000000]);

    if (! empty($conventionData)) {
        $user->convention()->create(array_merge([
            'recognition_mode' => 'folder_and_file',
            'frame_stand_mode' => 'auto',
        ], $conventionData));
    }

    return $user->fresh();
}

function setPhotoBoxPrice(int $price = PHOTO_BOX_PRICE): void
{
    setSettingFieldValue('photo_box_price', $price, [
        'name' => 'Giá hộp đựng ảnh phóng',
        'type' => 'number',
    ]);
}

/**
 * Chỉ 60x90 khung "Viền" mới có hộp.
 *
 * @param  string  $frameGroupName  Tên nhóm khung — "Viền" là nhóm DUY NHẤT có hộp.
 */
function createPhotoEnlargementProduct(
    string $frameGroupName = 'Viền',
    int $width = 60,
    int $height = 90,
    string $faceCode = '4K',
    string $faceName = '4K',
    string $frameTypeCode = 'BAC',
    string $frameTypeName = 'Bạc'
): Product {
    $category = ProductCategory::query()->firstOrCreate(
        ['code' => 'AP'],
        ['name' => 'Ảnh Phóng', 'is_active' => true]
    );

    $faceType = FaceType::query()->firstOrCreate(
        ['code' => $faceCode],
        ['name' => $faceName, 'is_active' => true]
    );

    $frameGroup = FrameGroup::query()->firstOrCreate(
        ['code' => 'FG_'.md5($frameGroupName)],
        ['name' => $frameGroupName, 'is_active' => true]
    );

    $frameType = FrameType::query()->firstOrCreate(
        ['code' => $frameTypeCode],
        ['name' => $frameTypeName, 'is_active' => true]
    );

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'AP'.$width.$height.'_'.md5($frameGroupName).'_'.$faceCode.'_'.$frameTypeCode.'_'.uniqid(),
        'name' => 'Ảnh phóng '.$width.'x'.$height.' '.$faceName.' '.$frameTypeName,
        'width_cm' => $width,
        'height_cm' => $height,
        'price' => 70000,
        'quantity' => 1,
        'extra_image_price' => 0, // tách phụ thu ảnh ra khỏi phép thử hộp
        'is_active' => true,
    ]);
}

function postPhotoEnlargementOrder(Product $product, ?string $albumBoxType, int $quantity = 1): TestResponse
{
    Storage::fake('public');
    $folder = auth()->user()->draftFolder();
    Storage::disk('public')->put($folder.'/uploads/photo-1.jpg', 'image-1');

    return test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => $quantity,
                'album_box_type' => $albumBoxType,
                'images' => ['/storage/'.$folder.'/uploads/photo-1.jpg'],
            ],
        ],
    ]);
}

it('charges the box when customer picks it on a 60x90 Viền frame', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Viền');

    $response = postPhotoEnlargementOrder($product, 'photo');

    // base 70.000 + hộp 40.000
    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.items.0.line_total', 110000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $product->code,
        'album_box' => true,
        'album_box_type' => 'photo',
        'box_price' => PHOTO_BOX_PRICE,
        'line_total' => 110000,
    ]);

    $item = OrderItem::query()->where('product_code', $product->code)->firstOrFail();
    expect($item->print_note)->toContain('Phụ kiện: Hộp đựng ảnh phóng (+40,000đ)');
});

it('does not charge the box when customer skips it on a 60x90 Viền frame', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Viền');

    $response = postPhotoEnlargementOrder($product, null);

    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 70000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $product->code,
        'album_box' => false,
        'box_price' => 0,
        'line_total' => 70000,
    ]);
});

it('refuses the box on a Viền frame that is not 60x90', function () {
    // Xưởng chỉ sản xuất hộp cỡ 60x90 — cỡ khác gửi 'photo' lên vẫn không tính tiền.
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Viền', 30, 45);

    $response = postPhotoEnlargementOrder($product, 'photo');

    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 70000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $product->code,
        'album_box' => false,
        'album_box_type' => null,
        'box_price' => 0,
    ]);
});

it('refuses the box on a 60x90 frame group other than Viền', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('AL5');

    $response = postPhotoEnlargementOrder($product, 'photo');

    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 70000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $product->code,
        'album_box' => false,
        'album_box_type' => null,
        'box_price' => 0,
    ]);
});

it('does not mistake "Không Viền" for the boxed frame group', function () {
    // Bẫy kinh điển: so khớp bằng contains("viền") sẽ nhận nhầm "Không Viền"
    // thành nhóm có hộp và tính tiền oan cho khách.
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Không Viền');

    postPhotoEnlargementOrder($product, 'photo')->assertOk();

    $this->assertDatabaseHas('order_items', [
        'product_code' => $product->code,
        'album_box' => false,
        'album_box_type' => null,
        'box_price' => 0,
    ]);
});

it('charges the box on a 60x90 "Bọc Viền" frame', function () {
    // Hồi quy sự cố 2026-08-22 10:54: nhóm khung id 4 bị đổi tên trong admin
    // "Viền" → "Bọc Viền". Luật so tên BẰNG nên ô tích hộp biến mất IM LẶNG —
    // không lỗi, không log. Test này khoá tên mới lại.
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Bọc Viền');

    $response = postPhotoEnlargementOrder($product, 'photo');

    // base 70.000 + hộp 40.000
    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 110000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $product->code,
        'album_box' => true,
        'album_box_type' => 'photo',
        'box_price' => PHOTO_BOX_PRICE,
        'line_total' => 110000,
    ]);
});

it('does not mistake "Không Bọc Viền" for the boxed frame group', function () {
    // Cùng cái bẫy contains() với "Không Viền", nhưng theo tên MỚI sau 22/08.
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Không Bọc Viền');

    postPhotoEnlargementOrder($product, 'photo')->assertOk();

    $this->assertDatabaseHas('order_items', [
        'product_code' => $product->code,
        'album_box' => false,
        'album_box_type' => null,
        'box_price' => 0,
    ]);
});

it('blocks album box types from leaking into a photo enlargement', function () {
    // Gửi 'standard' cho ảnh phóng không được tính giá hộp album 130k.
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Viền', 30, 45);

    $response = postPhotoEnlargementOrder($product, 'standard');

    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 70000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $product->code,
        'album_box' => false,
        'box_price' => 0,
    ]);
});

it('ignores the photo box type outside Ảnh Phóng', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());

    $category = ProductCategory::query()->create([
        'code' => 'AB',
        'name' => 'Ảnh Bàn',
        'is_active' => true,
    ]);

    // products.face_type_id / frame_group_id / frame_type_id đều NOT NULL — sản phẩm
    // dựng thiếu quan hệ sẽ nổ ràng buộc trước cả khi chạm tới logic hộp.
    $faceType = FaceType::query()->firstOrCreate(['code' => '4K'], ['name' => '4K', 'is_active' => true]);
    $frameGroup = FrameGroup::query()->firstOrCreate(['code' => 'KHONG'], ['name' => 'Không khung', 'is_active' => true]);
    $frameType = FrameType::query()->firstOrCreate(['code' => 'BAC'], ['name' => 'Bạc', 'is_active' => true]);

    $product = Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'AB1015',
        'name' => 'Ảnh bàn 10x15',
        'width_cm' => 10,
        'height_cm' => 15,
        'price' => 50000,
        'quantity' => 1,
        'extra_image_price' => 0,
        'is_active' => true,
    ]);

    $response = postPhotoEnlargementOrder($product, 'photo');

    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 50000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => 'AB1015',
        'album_box' => false,
        'album_box_type' => null,
        'box_price' => 0,
    ]);
});

/**
 * MỘT HỘP CHO MỖI ẢNH IN RA (khách chốt 2026-09-09).
 *
 * Trước đó hộp nhân `order_items.quantity` (số bộ) như mọi phụ kiện khác. Nhưng với Ảnh
 * Phóng, ảnh khách gửi thêm rơi vào `extra_quantity` chứ KHÔNG cộng vào `quantity` — nên
 * đơn 2 ảnh chỉ thu MỘT hộp trong khi xưởng phải đóng đủ hai. Quét sổ 09/09/2026 tìm ra 3
 * đơn thu thiếu 30.000đ: 26016M, 2601BI, 2601HA.
 *
 * Ảnh Phóng là chuyên mục copy-based ("in N bản từ cùng 1 ảnh") nên số ảnh in ra
 * = `ảnh upload × số bộ`, KHÔNG phải `uploaded_quantity`.
 */
function postPhotoEnlargementOrderWith(Product $product, int $packageQuantity, int $imageCount): TestResponse
{
    Storage::fake('public');
    $folder = auth()->user()->draftFolder();

    $images = [];
    for ($i = 1; $i <= $imageCount; $i++) {
        Storage::disk('public')->put("{$folder}/uploads/photo-{$i}.jpg", "image-{$i}");
        $images[] = "/storage/{$folder}/uploads/photo-{$i}.jpg";
    }

    return test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => $packageQuantity,
                'album_box_type' => 'photo',
                'images' => $images,
            ],
        ],
    ]);
}

it('tính MỘT hộp cho MỖI ảnh in ra, không phải mỗi bộ — đúng ca đơn 2601BI', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Viền');
    $product->update(['extra_image_price' => 70000]);

    // 1 bộ, 2 ảnh: ảnh thứ hai là ảnh VƯỢT (extra_quantity = 1).
    $response = postPhotoEnlargementOrderWith($product, packageQuantity: 1, imageCount: 2);

    // 1 ảnh kèm 70.000 + 2 hộp 40.000 + 1 ảnh vượt 70.000 = 220.000.
    // Luật cũ ra 180.000 (chỉ MỘT hộp) — đúng khoản thiếu của đơn 2601BI.
    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 220000);

    $item = OrderItem::query()->where('product_code', $product->code)->firstOrFail();

    expect($item->box_price)->toBe(PHOTO_BOX_PRICE)
        ->and($item->box_quantity)->toBe(2)
        ->and($item->boxQuantity())->toBe(2)
        ->and($item->print_note)->toContain('Phụ kiện: Hộp đựng ảnh phóng ×2 (+80,000đ)');
});

it('số hộp nhân cả số bộ: 2 ảnh × 3 bộ = 6 hộp', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Viền');
    $product->update(['extra_image_price' => 70000]);

    $response = postPhotoEnlargementOrderWith($product, packageQuantity: 3, imageCount: 2);

    // Ảnh in ra = 2 ảnh × 3 bản = 6. Tiền hàng 3 bộ × 70.000 = 210.000,
    // ảnh vượt (2-1) × 3 bản × 70.000 = 210.000, hộp 6 × 40.000 = 240.000.
    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 660000);

    $item = OrderItem::query()->where('product_code', $product->code)->firstOrFail();

    expect($item->box_quantity)->toBe(6)
        ->and($item->extra_quantity)->toBe(3);
});

it('một ảnh một bộ vẫn đúng một hộp — không phá hành vi cũ', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    Sanctum::actingAs(createPhotoBoxUser());
    $product = createPhotoEnlargementProduct('Viền');

    $response = postPhotoEnlargementOrderWith($product, packageQuantity: 1, imageCount: 1);

    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 110000);

    expect(OrderItem::query()->where('product_code', $product->code)->firstOrFail()->box_quantity)->toBe(1);
});

it('HỘP ALBUM vẫn đếm theo BỘ, không theo tờ — hai loại hộp hai luật khác nhau', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);

    setSettingFieldValue('album_box_standard_price', 130000, [
        'name' => 'Giá hộp album nhỏ',
        'type' => 'number',
    ]);

    Sanctum::actingAs(createPhotoBoxUser());

    $category = ProductCategory::query()->firstOrCreate(
        ['code' => 'AB'],
        ['name' => 'Album', 'is_active' => true]
    );
    $frameGroup = FrameGroup::query()->firstOrCreate(
        ['code' => 'FG_DA_TRON'],
        ['name' => 'Bìa Da Trơn', 'is_active' => true]
    );
    $faceType = FaceType::query()->firstOrCreate(
        ['code' => 'PP'],
        ['name' => 'PP', 'is_active' => true]
    );
    $frameType = FrameType::query()->firstOrCreate(
        ['code' => 'DA'],
        ['name' => 'Da', 'is_active' => true]
    );

    $product = Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'AB2535-10T',
        'name' => 'Album 25x35 10 tờ',
        'width_cm' => 25,
        'height_cm' => 35,
        'price' => 560000,
        'quantity' => 10,
        'extra_image_price' => 45000,
        'is_active' => true,
    ]);

    Storage::fake('public');
    $folder = auth()->user()->draftFolder();
    $images = [];
    for ($i = 1; $i <= 12; $i++) {
        Storage::disk('public')->put("{$folder}/uploads/sheet-{$i}.jpg", "sheet-{$i}");
        $images[] = "/storage/{$folder}/uploads/sheet-{$i}.jpg";
    }

    $response = $this->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'items' => [[
            'product_id' => $product->id,
            'quantity' => 1,
            'album_box_type' => 'standard',
            'orientation' => 'Ngang',
            'images' => $images,
        ]],
    ]);

    // 560.000 + MỘT hộp 130.000 + 2 tờ vượt × 45.000 = 780.000.
    // Nếu hộp album cũng đếm theo tờ thì đơn này vọt lên 2.000.000đ.
    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 780000);

    expect(OrderItem::query()->where('product_code', 'AB2535-10T')->firstOrFail()->box_quantity)->toBe(1);
});

it('automatically charges photo box for 4K 60x90 Viền Bạc when large_photo_box_4k convention is enabled', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    $user = createPhotoBoxUser(['large_photo_box_4k' => true, 'large_photo_box_4km' => false]);
    Sanctum::actingAs($user);

    $prod4k = createPhotoEnlargementProduct('Viền', 60, 90, '4K', '4K', 'BAC', 'Bạc');
    $response = postPhotoEnlargementOrder($prod4k, null);

    // base 70.000 + hộp 40.000
    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.items.0.line_total', 110000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $prod4k->code,
        'album_box' => true,
        'album_box_type' => 'photo',
        'box_price' => PHOTO_BOX_PRICE,
        'line_total' => 110000,
    ]);
});

it('does not charge photo box for 4KM 60x90 when only large_photo_box_4k convention is enabled', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    $user = createPhotoBoxUser(['large_photo_box_4k' => true, 'large_photo_box_4km' => false]);
    Sanctum::actingAs($user);

    $prod4km = createPhotoEnlargementProduct('Viền', 60, 90, '4K MO', '4K Mờ', 'BAC', 'Bạc');
    $response = postPhotoEnlargementOrder($prod4km, null);

    // Không tính hộp: 70.000
    $response->assertOk()
        ->assertJsonPath('result.items.0.line_total', 70000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $prod4km->code,
        'album_box' => false,
        'box_price' => 0,
        'line_total' => 70000,
    ]);
});

it('automatically charges photo box for 4KM 60x90 Viền Trắng when large_photo_box_4km convention is enabled', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    $user = createPhotoBoxUser(['large_photo_box_4k' => false, 'large_photo_box_4km' => true]);
    Sanctum::actingAs($user);

    $prod4km = createPhotoEnlargementProduct('Viền', 60, 90, '4K MO', '4K Mờ', 'MT', 'Trắng');
    $response = postPhotoEnlargementOrder($prod4km, null);

    // base 70.000 + hộp 40.000
    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.items.0.line_total', 110000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $prod4km->code,
        'album_box' => true,
        'album_box_type' => 'photo',
        'box_price' => PHOTO_BOX_PRICE,
        'line_total' => 110000,
    ]);
});

it('multiplies photo box price by quantity when customer orders multiple copies of boxed photo', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    setPhotoBoxPrice();

    $user = createPhotoBoxUser(['large_photo_box_4k' => true]);
    Sanctum::actingAs($user);

    $prod4k = createPhotoEnlargementProduct('Viền', 60, 90, '4K', '4K', 'BAC', 'Bạc');
    $response = postPhotoEnlargementOrder($prod4k, null, 3);

    // 3 x 70.000 + 3 x 40.000 = 210.000 + 120.000 = 330.000
    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.items.0.line_total', 330000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => $prod4k->code,
        'album_box' => true,
        'album_box_type' => 'photo',
        'box_quantity' => 3,
        // `box_price` is the UNIT price; the count lives in `box_quantity` (see the 2601BI case above).
        'box_price' => PHOTO_BOX_PRICE,
        'line_total' => 330000,
    ]);
});
