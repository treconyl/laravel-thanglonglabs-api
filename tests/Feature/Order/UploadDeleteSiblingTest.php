<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Ảnh đơn luôn đi theo cặp `{base}.{ext}` (ảnh gốc cho máy upscale) +
 * `{base}_preview.webp` (bản nhẹ cho app). Xoá lẻ một nửa để lại nửa kia mồ côi,
 * rồi `storage:cleanup-public` dọn nốt sau 1 giờ — đó chính là cách đơn 2600LC
 * mất ảnh gốc mà form vẫn còn ôm URL preview đã chết.
 */
beforeEach(function () {
    Storage::fake('public');

    Sanctum::actingAs(User::query()->create([
        'name' => 'Khach xoa anh',
        // Khách chỉ được xoá trong thư mục nháp của mình (`draftFolder()`).
        'shop_name' => 'SHOP TEST',
        'username' => 'upload-delete-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0917000###'),
        'password' => Hash::make('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_USER,
        'email_verified_at' => now(),
    ]));
});

function uploadDir(): string
{
    return auth()->user()->draftFolder().'/orders/August2026/20';
}

it('deletes the full-res original together with the preview', function () {
    Storage::disk('public')->put(uploadDir().'/1.jpg', 'original');
    Storage::disk('public')->put(uploadDir().'/1_preview.webp', 'preview');

    test()->deleteJson('/api/v1/user/upload', [
        'path' => '/storage/'.uploadDir().'/1_preview.webp',
    ])->assertOk()->assertJsonPath('status', true);

    Storage::disk('public')->assertMissing(uploadDir().'/1_preview.webp');
    Storage::disk('public')->assertMissing(uploadDir().'/1.jpg');
});

it('deletes the preview together with the original when the original path is sent', function () {
    Storage::disk('public')->put(uploadDir().'/1.jpg', 'original');
    Storage::disk('public')->put(uploadDir().'/1_preview.webp', 'preview');

    test()->deleteJson('/api/v1/user/upload', [
        'path' => '/storage/'.uploadDir().'/1.jpg',
    ])->assertOk();

    Storage::disk('public')->assertMissing(uploadDir().'/1.jpg');
    Storage::disk('public')->assertMissing(uploadDir().'/1_preview.webp');
});

it('leaves a look-alike neighbour alone', function () {
    Storage::disk('public')->put(uploadDir().'/1.jpg', 'original');
    Storage::disk('public')->put(uploadDir().'/1_preview.webp', 'preview');
    // Khách tải trùng tên `1.jpg` lần hai → dedupe thành `1_1.jpg`. Cùng bắt đầu
    // bằng "1" nên khớp lỏng là xoá nhầm ảnh của lần tải kia.
    Storage::disk('public')->put(uploadDir().'/1_1.jpg', 'other original');
    Storage::disk('public')->put(uploadDir().'/1_1_preview.webp', 'other preview');

    test()->deleteJson('/api/v1/user/upload', [
        'path' => '/storage/'.uploadDir().'/1_preview.webp',
    ])->assertOk();

    Storage::disk('public')->assertMissing(uploadDir().'/1.jpg');
    Storage::disk('public')->assertExists(uploadDir().'/1_1.jpg');
    Storage::disk('public')->assertExists(uploadDir().'/1_1_preview.webp');
});

it('refuses to delete a file in another shop folder', function () {
    Storage::disk('public')->put('OTHER SHOP/orders/August2026/20/1.jpg', 'original');

    test()->deleteJson('/api/v1/user/upload', [
        'path' => '/storage/OTHER SHOP/orders/August2026/20/1.jpg',
    ])->assertJsonPath('status', false);

    Storage::disk('public')->assertExists('OTHER SHOP/orders/August2026/20/1.jpg');
});
