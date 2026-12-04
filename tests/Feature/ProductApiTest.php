<?php

use App\Models\FaceType;
use App\Models\FrameGroup;
use App\Models\FrameType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createProductDomain(array $overrides = []): Product
{
    $category = ProductCategory::query()->create([
        'code' => $overrides['category_code'] ?? 'GOA4',
        'name' => $overrides['category_name'] ?? 'Anh A4 khung go',
        'is_active' => true,
    ]);

    $faceType = FaceType::query()->create([
        'code' => $overrides['face_type_code'] ?? '4K',
        'name' => $overrides['face_type_name'] ?? '4K',
        'is_active' => true,
    ]);

    $frameGroup = FrameGroup::query()->create([
        'code' => $overrides['frame_group_code'] ?? 'HK',
        'name' => $overrides['frame_group_name'] ?? 'Hop kim',
        'is_active' => true,
    ]);

    $frameType = FrameType::query()->create([
        'code' => $overrides['frame_type_code'] ?? 'VN',
        'name' => $overrides['frame_type_name'] ?? 'Vien nhua',
        'is_active' => true,
    ]);

    return Product::query()->create([
        'product_category_id' => $category->id,
        'face_type_id' => $faceType->id,
        'frame_group_id' => $frameGroup->id,
        'frame_type_id' => $frameType->id,
        'code' => $overrides['code'] ?? 'GOA4_VN_4K_10',
        'name' => $overrides['name'] ?? 'Anh A4 khung go vien nhua 4K 10 anh',
        'width_cm' => $overrides['width_cm'] ?? 20,
        'height_cm' => $overrides['height_cm'] ?? 30,
        'price' => $overrides['price'] ?? 250000,
        'quantity' => $overrides['quantity'] ?? 10,
        'display_sizes' => $overrides['display_sizes'] ?? [
            ['width_cm' => $overrides['width_cm'] ?? 20, 'height_cm' => $overrides['height_cm'] ?? 30, 'quantity' => $overrides['quantity'] ?? 10],
        ],
        'extra_image_price' => $overrides['extra_image_price'] ?? 15000,
        'color_name' => $overrides['color_name'] ?? 'AL1A',
        'description' => $overrides['description'] ?? null,
        'is_active' => $overrides['is_active'] ?? true,
    ]);
}

it('lists active product categories and products on public api', function () {
    $product = createProductDomain();

    $this->getJson('/api/product-categories')
        ->assertOk()
        ->assertJsonPath('data.0.code', 'GOA4');

    $this->getJson('/api/products')
        ->assertOk()
        ->assertJsonPath('data.0.code', $product->code)
        ->assertJsonPath('data.0.category_code', 'GOA4')
        ->assertJsonPath('data.0.face_type_code', '4K')
        ->assertJsonPath('data.0.frame_group_code', 'HK')
        ->assertJsonPath('data.0.frame_type_code', 'VN')
        ->assertJsonPath('data.0.display_sizes.0.width_cm', 20)
        ->assertJsonPath('data.0.size_summary', '10 ảnh 20x30');
});

it('shows product detail on public api', function () {
    $product = createProductDomain([
        'code' => 'GOA4_AL_8K_20',
        'name' => 'Anh A4 hop kim AL 8K 20 anh',
        'face_type_code' => '8K',
        'face_type_name' => '8K',
        'frame_type_code' => 'AL',
        'frame_type_name' => 'Hop kim AL',
        'quantity' => 20,
        'display_sizes' => [
            ['width_cm' => 15, 'height_cm' => 20, 'quantity' => 10],
            ['width_cm' => 30, 'height_cm' => 50, 'quantity' => 1],
        ],
        'extra_image_price' => 12000,
    ]);

    $this->getJson('/api/products/'.$product->id)
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.code', 'GOA4_AL_8K_20')
        ->assertJsonPath('result.quantity', 20)
        ->assertJsonPath('result.color_name', 'AL1A')
        ->assertJsonPath('result.extra_image_price', 12000)
        ->assertJsonPath('result.display_sizes.1.height_cm', 50)
        ->assertJsonPath('result.size_summary', '10 ảnh 15x20, 30x50');
});

it('duplicates selected products on admin api with unique code and name', function () {
    $user = User::factory()->create([
        'username' => 'admin-test-duplicate',
        'is_staff' => User::IS_STAFF,
        'status' => User::ACTIVE,
    ]);
    Sanctum::actingAs($user);

    $product = createProductDomain([
        'code' => 'GOA4_VN_4K_10',
        'name' => 'Anh A4 khung go vien nhua 4K 10 anh',
    ]);

    Product::query()->create([
        'product_category_id' => $product->product_category_id,
        'face_type_id' => $product->face_type_id,
        'frame_group_id' => $product->frame_group_id,
        'frame_type_id' => $product->frame_type_id,
        'code' => 'GOA4_VN_4K_10-COPY',
        'name' => 'Anh A4 khung go vien nhua 4K 10 anh (Copy)',
        'width_cm' => $product->width_cm,
        'height_cm' => $product->height_cm,
        'price' => $product->price,
        'quantity' => $product->quantity,
        'extra_image_price' => $product->extra_image_price,
        'color_name' => $product->color_name,
        'description' => $product->description,
        'is_active' => $product->is_active,
    ]);

    $response = $this->postJson('/api/v1/admin/products-bulk-duplicate', [
        'ids' => [$product->id],
    ]);

    $response
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.0.code', 'GOA4_VN_4K_10-COPY-2')
        ->assertJsonPath('result.0.name', 'Anh A4 khung go vien nhua 4K 10 anh (Copy 2)')
        ->assertJsonPath('result.0.price', 250000)
        ->assertJsonPath('result.0.display_sizes.0.quantity', 10);

    $this->assertDatabaseHas('products', [
        'code' => 'GOA4_VN_4K_10-COPY-2',
        'name' => 'Anh A4 khung go vien nhua 4K 10 anh (Copy 2)',
        'price' => 250000,
        'quantity' => 10,
    ]);
});
