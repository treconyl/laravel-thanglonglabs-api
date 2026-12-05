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
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createCoverNamingUser(): User
{
    $user = User::query()->create([
        'name' => 'Cover Naming User',
        'username' => 'cover-naming-user',
        'email' => 'cover-naming@example.com',
        'phone' => '0907555444',
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
        'allow_debt' => false,
        'debt_limit' => 0,
    ]);

    $user->wallet()->update(['balance' => 5000000]);

    return $user->fresh();
}

function createCoverNamingAlbum(): Product
{
    $category = ProductCategory::query()->create([
        'code' => 'ALBUM',
        'name' => 'ALBUM',
        'is_active' => true,
    ]);

    $faceType = FaceType::query()->create([
        'code' => 'A15',
        'name' => '15 tờ',
        'is_active' => true,
    ]);

    $frameGroup = FrameGroup::query()->create([
        'code' => 'BIA',
        'name' => 'Bìa da',
        'is_active' => true,
    ]);

    $frameType = FrameType::query()->create([
        'code' => 'DA10',
        'name' => 'Da 10',
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'AB2538_15T',
        'name' => 'Album 25x38 15 tờ',
        'width_cm' => 25,
        'height_cm' => 38,
        'price' => 300000,
        'quantity' => 15,
        'extra_image_price' => 0,
        'is_active' => true,
    ]);
}

/**
 * Album 15 tờ + bìa da ⇒ backend bắt buộc đủ 16 ảnh (15 tờ ruột + 1 allowance ảnh bìa)
 * mới cho tạo đơn, thiếu là 422 trước khi chạm tới logic đặt tên.
 *
 * @return array<int, string>
 */
function putCoverNamingSheets(User $user, int $count): array
{
    $paths = [];

    for ($index = 1; $index <= $count; $index++) {
        Storage::disk('public')->put($user->draftFolder()."/uploads/sheet-{$index}.jpg", "sheet-{$index}");
        $paths[] = "/storage/{$user->draftFolder()}/uploads/sheet-{$index}.jpg";
    }

    return $paths;
}

it('names the album cover ANH-BIA and restarts the sheet numbering at 001', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');

    $user = createCoverNamingUser();

    // Ảnh bìa đi qua subfolder `covers` (ImageUploader của trang tạo đơn),
    // ảnh ruột nằm ở thư mục upload thường.
    Storage::disk('public')->put($user->draftFolder().'/cover-naming-user/July2026/28/covers/bia-album.jpg', 'cover');
    $sheets = putCoverNamingSheets($user, 15);

    Sanctum::actingAs($user);
    $product = createCoverNamingAlbum();

    $response = test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 1,
                'images' => [
                    '/storage/'.$user->draftFolder().'/cover-naming-user/July2026/28/covers/bia-album.jpg',
                    ...$sheets,
                ],
            ],
        ],
    ]);

    $response->assertOk()->assertJsonPath('status', true);

    $item = OrderItem::query()->where('product_code', 'AB2538_15T')->firstOrFail();
    $images = $item->images;

    expect($images)->toHaveCount(16);
    expect(basename($images[0]))->toContain('_ANH-BIA.jpg');
    expect(basename($images[0]))->not->toContain('_001');
    expect(basename($images[1]))->toContain('_001.jpg');
    expect(basename($images[2]))->toContain('_002.jpg');
    // Tờ cuối vẫn đếm theo ruột (15 tờ), không cộng thêm ảnh bìa.
    expect(basename($images[15]))->toContain('_015.jpg');
});

it('keeps the ANH-BIA label out of non-cover uploads', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);
    Storage::fake('public');

    // Không có ảnh nào đi qua subfolder `covers` → không tin nào được gắn nhãn bìa.
    $user = createCoverNamingUser();
    $sheets = putCoverNamingSheets($user, 16);

    Sanctum::actingAs($user);
    $product = createCoverNamingAlbum();

    $response = test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'items' => [
            [
                'product_id' => $product->id,
                'quantity' => 1,
                'images' => $sheets,
            ],
        ],
    ]);

    $response->assertOk()->assertJsonPath('status', true);

    $item = OrderItem::query()->where('product_code', 'AB2538_15T')->firstOrFail();

    expect(basename($item->images[0]))->toContain('_001.jpg');
    expect(basename($item->images[1]))->toContain('_002.jpg');
    expect(implode(',', $item->images))->not->toContain('ANH-BIA');
});
