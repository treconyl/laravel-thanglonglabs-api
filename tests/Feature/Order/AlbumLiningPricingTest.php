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

function createAlbumLiningUser(): User
{
    $user = User::query()->create([
        'name' => 'Album Lining User',
        'username' => 'album-lining-user',
        'email' => 'album-lining@example.com',
        'phone' => '0907777888',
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

function createAlbumProduct(): Product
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
        'code' => 'BD1',
        'name' => 'Bìa da nâu',
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => 'ALBUM_20x30_15',
        'name' => 'Album 20x30 15 tờ',
        'width_cm' => 20,
        'height_cm' => 30,
        'price' => 300000,
        'quantity' => 10,
        'extra_image_price' => 0, // tách phụ thu ảnh ra khỏi phép thử lót
        'orientation' => 'Ngang',
        'is_active' => true,
    ]);
}

/**
 * @param  array<int, string>  $images
 */
function postAlbumOrder(array $images, bool $albumLining): TestResponse
{
    return test()->postJson('/api/v1/user/orders', [
        'delivery_name' => 'Test Delivery',
        'delivery_phone' => '0901234567',
        'delivery_address' => '123 Test Street',
        'couple_name' => 'Chú rể Test & Cô dâu Test',
        'bride_name' => 'Cô dâu Test',
        'groom_name' => 'Chú rể Test',
        'items' => [
            [
                'product_id' => createAlbumProduct()->id,
                'quantity' => 1,
                'orientation' => 'Ngang',
                'album_lining' => $albumLining,
                'images' => $images,
            ],
        ],
    ]);
}

/**
 * @return array<int, string>
 */
function fakeAlbumImages(int $count): array
{
    Storage::fake('public');
    foreach (range(1, $count) as $number) {
        Storage::disk('public')->put(auth()->user()->draftFolder().'/uploads/album-'.$number.'.jpg', 'image-'.$number);
    }

    return collect(range(1, $count))
        ->map(fn ($number) => '/storage/'.auth()->user()->draftFolder().'/uploads/album-'.$number.'.jpg')
        ->all();
}

it('charges album lining when sheets exceed threshold and customer opts in', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);

    $user = createAlbumLiningUser();
    Sanctum::actingAs($user);
    $images = fakeAlbumImages(20); // 20 tờ > 15 (ngưỡng mặc định)

    $response = postAlbumOrder($images, albumLining: true);

    // base 300.000 + lót 50.000 = 350.000 (extra_image_price = 0)
    $response->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.total_amount', 350000)
        ->assertJsonPath('result.items.0.line_total', 350000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => 'ALBUM_20x30_15',
        'album_lining' => true,
        'lining_price' => 50000,
        'line_total' => 350000,
    ]);

    $item = OrderItem::query()->where('product_code', 'ALBUM_20x30_15')->firstOrFail();
    expect($item->print_note)->toContain('Phụ kiện: Lót album (+50,000đ)');
});

it('charges album lining when sheets are exactly at threshold and customer opts in', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);

    // 15 tờ = ngưỡng, có tính lót khi >= 15. Album cần 1 ảnh bìa (`$allowance`), nên 16 ảnh = 15 tờ + bìa.
    $user = createAlbumLiningUser();
    Sanctum::actingAs($user);
    $images = fakeAlbumImages(16);

    $response = postAlbumOrder($images, albumLining: true);

    $response->assertOk()
        ->assertJsonPath('result.total_amount', 350000)
        ->assertJsonPath('result.items.0.line_total', 350000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => 'ALBUM_20x30_15',
        'album_lining' => true,
        'lining_price' => 50000,
        'line_total' => 350000,
    ]);
});

it('always lines the album for free when sheets are below threshold', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);

    $user = createAlbumLiningUser();
    Sanctum::actingAs($user);
    $images = fakeAlbumImages(14); // 14 tờ < 15 (ngưỡng) -> mặc định có lót, miễn phí

    $response = postAlbumOrder($images, albumLining: true);

    $response->assertOk()
        ->assertJsonPath('result.total_amount', 300000)
        ->assertJsonPath('result.items.0.line_total', 300000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => 'ALBUM_20x30_15',
        'album_lining' => true,
        'lining_price' => 0,
        'line_total' => 300000,
    ]);

    $item = OrderItem::query()->where('product_code', 'ALBUM_20x30_15')->firstOrFail();
    expect((string) $item->print_note)->not->toContain('Lót album');
});

it('lines the album for free below threshold even when the customer opts out', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);

    // Dưới ngưỡng thì lót là mặc định, khách không có quyền bỏ chọn.
    $user = createAlbumLiningUser();
    Sanctum::actingAs($user);
    $images = fakeAlbumImages(14);

    $response = postAlbumOrder($images, albumLining: false);

    $response->assertOk()
        ->assertJsonPath('result.total_amount', 300000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => 'ALBUM_20x30_15',
        'album_lining' => true,
        'lining_price' => 0,
        'line_total' => 300000,
    ]);
});

it('does not charge album lining when customer does not opt in', function () {
    Bus::fake([ComposeOrderImagesJob::class, GenerateOrderRecognitionArtifactsJob::class]);

    $user = createAlbumLiningUser();
    Sanctum::actingAs($user);
    $images = fakeAlbumImages(20); // đủ điều kiện số tờ nhưng khách không chọn lót

    $response = postAlbumOrder($images, albumLining: false);

    $response->assertOk()
        ->assertJsonPath('result.total_amount', 300000)
        ->assertJsonPath('result.items.0.line_total', 300000);

    $this->assertDatabaseHas('order_items', [
        'product_code' => 'ALBUM_20x30_15',
        'album_lining' => false,
        'lining_price' => 0,
    ]);
});
