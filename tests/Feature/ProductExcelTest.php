<?php

use App\Models\User;
use App\Support\Xlsx\SimpleXlsxWorkbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createCatalogAdmin(): User
{
    return User::query()->create([
        'name' => 'Catalog Admin',
        'username' => 'catalog-admin',
        'email' => 'catalog-admin@example.com',
        'phone' => '0909000001',
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);
}

function productWorkbookUpload(array $sheets, string $name = 'products.xlsx'): UploadedFile
{
    $tempPath = tempnam(sys_get_temp_dir(), 'product-workbook-');
    $xlsxPath = $tempPath.'.xlsx';
    @unlink($tempPath);

    app(SimpleXlsxWorkbook::class)->write($sheets, $xlsxPath);

    return new UploadedFile(
        $xlsxPath,
        $name,
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        null,
        true
    );
}

it('downloads the new product import template', function () {
    Sanctum::actingAs(createCatalogAdmin());

    $this->get('/api/v1/admin/products/import-template')
        ->assertOk()
        ->assertDownload('products-import-template.xlsx');
});

it('imports and upserts categories lookups and products by code', function () {
    Sanctum::actingAs(createCatalogAdmin());

    $firstUpload = productWorkbookUpload([
        [
            'name' => 'products',
            'rows' => [
                ['code', 'name', 'category_code', 'width_cm', 'height_cm', 'face_type_code', 'frame_group_code', 'frame_type_code', 'price', 'quantity', 'display_sizes', 'extra_image_price', 'color_name', 'size_summary', 'orientation', 'description', 'is_active'],
                ['GOA4_VN_4K_10', 'Anh A4 go 10 anh', 'GOA4', 20, 30, '4K', 'HK', 'VN', 250000, 10, '10@20x30; 1@30x50', 15000, 'AL1A', null, null, 'Dot 1', 1],
            ],
        ],
        [
            'name' => 'product_categories',
            'rows' => [
                ['code', 'name'],
                ['GOA4', 'Anh A4 khung go'],
            ],
        ],
        [
            'name' => 'lookup',
            'rows' => [
                ['face_type_code', 'face_type_name', null, 'frame_group_code', 'frame_group_name', null, 'frame_type_code', 'frame_type_name'],
                ['4K', '4K', null, 'HK', 'Hop kim', null, 'VN', 'Vien nhua'],
            ],
        ],
    ]);

    $this->post('/api/v1/admin/products/import', ['file' => $firstUpload])
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('result.products', 1);

    $this->assertDatabaseHas('product_categories', ['code' => 'GOA4', 'name' => 'Anh A4 khung go']);
    $this->assertDatabaseHas('face_types', ['code' => '4K']);
    $this->assertDatabaseHas('frame_groups', ['code' => 'HK']);
    $this->assertDatabaseHas('frame_types', ['code' => 'VN']);
    $this->assertDatabaseHas('products', ['code' => 'GOA4_VN_4K_10', 'price' => 250000, 'color_name' => 'AL1A']);
    expect(\App\Models\Product::query()->where('code', 'GOA4_VN_4K_10')->first()?->display_sizes)
        ->toBe([
            ['width_cm' => 20, 'height_cm' => 30, 'quantity' => 10],
            ['width_cm' => 30, 'height_cm' => 50, 'quantity' => 1],
        ]);

    $secondUpload = productWorkbookUpload([
        [
            'name' => 'products',
            'rows' => [
                ['code', 'name', 'category_code', 'width_cm', 'height_cm', 'face_type_code', 'frame_group_code', 'frame_type_code', 'price', 'quantity', 'display_sizes', 'extra_image_price', 'color_name', 'size_summary', 'orientation', 'description', 'is_active'],
                ['GOA4_VN_4K_10', 'Anh A4 go 10 anh update', 'GOA4', 20, 30, '4K', 'HK', 'VN', 275000, 10, '8@15x20; 2@20x30', 18000, 'AL1B', null, null, 'Dot 2', 1],
            ],
        ],
        [
            'name' => 'product_categories',
            'rows' => [
                ['code', 'name'],
                ['GOA4', 'Anh A4 khung go'],
            ],
        ],
        [
            'name' => 'lookup',
            'rows' => [
                ['face_type_code', 'face_type_name', null, 'frame_group_code', 'frame_group_name', null, 'frame_type_code', 'frame_type_name'],
                ['4K', '4K', null, 'HK', 'Hop kim', null, 'VN', 'Vien nhua'],
            ],
        ],
    ]);

    $this->post('/api/v1/admin/products/import', ['file' => $secondUpload])
        ->assertOk()
        ->assertJsonPath('status', true);

    $this->assertDatabaseHas('products', [
        'code' => 'GOA4_VN_4K_10',
        'name' => 'Anh A4 go 10 anh update',
        'price' => 275000,
        'extra_image_price' => 18000,
        'color_name' => 'AL1B',
    ]);
    expect(\App\Models\Product::query()->where('code', 'GOA4_VN_4K_10')->first()?->display_sizes)
        ->toBe([
            ['width_cm' => 15, 'height_cm' => 20, 'quantity' => 8],
            ['width_cm' => 20, 'height_cm' => 30, 'quantity' => 2],
        ]);
});
