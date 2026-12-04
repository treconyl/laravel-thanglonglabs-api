<?php

use Illuminate\Support\Facades\Storage;

/**
 * `orders:dedupe-draft-images` dọn phần trùng ĐÃ nằm sẵn trên đĩa — thứ mà bản vá
 * khử trùng lặp lúc tải lên không với tới được (nó chỉ chặn cái sinh ra từ nay).
 *
 * Hai bất biến quan trọng nhất:
 * - Mặc định KHÔNG xoá gì (dry-run) và KHÔNG đụng nhóm trùng nằm hoàn toàn trong nháp.
 * - Không bao giờ đụng thư mục đơn, `admin/`, `delivery_proofs/`.
 */
function putDraft(string $path, string $content, ?int $ageHours = null): void
{
    Storage::disk('public')->put($path, $content);

    if ($ageHours !== null) {
        touch(Storage::disk('public')->path($path), now()->subHours($ageHours)->getTimestamp());
    }
}

it('xoa ban nhap co noi dung DA nam trong thu muc don', function () {
    Storage::fake('public');

    // Đơn đã tạo, đã có bản sao riêng trong thư mục đơn.
    putDraft('September2026/08/SHOP/2601AA/2601AA-01/20x30_trang_001.jpg', 'ANH-CUOI');
    putDraft('SHOP/orders/September2026/08/con_sot.jpg', 'ANH-CUOI', 48);
    putDraft('SHOP/orders/September2026/08/con_sot_preview.webp', 'preview', 48);

    $this->artisan('orders:dedupe-draft-images', ['--force' => true])->assertSuccessful();

    expect(Storage::disk('public')->exists('SHOP/orders/September2026/08/con_sot.jpg'))->toBeFalse()
        // Preview đi kèm phải chết theo, đừng để rác trỏ vào ảnh gốc không còn.
        ->and(Storage::disk('public')->exists('SHOP/orders/September2026/08/con_sot_preview.webp'))->toBeFalse()
        // Thư mục ĐƠN tuyệt đối không được đụng.
        ->and(Storage::disk('public')->exists('September2026/08/SHOP/2601AA/2601AA-01/20x30_trang_001.jpg'))->toBeTrue();
});

it('mac dinh chi bao cao, khong xoa gi', function () {
    Storage::fake('public');

    putDraft('September2026/08/SHOP/2601AA/2601AA-01/20x30_trang_001.jpg', 'ANH-CUOI');
    putDraft('SHOP/orders/September2026/08/con_sot.jpg', 'ANH-CUOI', 48);

    $this->artisan('orders:dedupe-draft-images')->assertSuccessful();

    expect(Storage::disk('public')->exists('SHOP/orders/September2026/08/con_sot.jpg'))->toBeTrue();
});

it('khong dung file con moi hon --min-age-hours', function () {
    Storage::fake('public');

    putDraft('September2026/08/SHOP/2601AA/2601AA-01/20x30_trang_001.jpg', 'ANH-CUOI');
    // Vừa tải lên 1 tiếng trước — khách có thể đang dựng đơn với ảnh này.
    putDraft('SHOP/orders/September2026/08/vua_tai.jpg', 'ANH-CUOI', 1);

    $this->artisan('orders:dedupe-draft-images', ['--force' => true])->assertSuccessful();

    expect(Storage::disk('public')->exists('SHOP/orders/September2026/08/vua_tai.jpg'))->toBeTrue();
});

it('chi gop nhom trung trong nhap khi co --collapse, va giu ban CU NHAT', function () {
    Storage::fake('public');

    // Ba bản y hệt nhau, không bản nào có mặt trong thư mục đơn.
    putDraft('SHOP/orders/September2026/08/anh.jpg', 'BA-BAN-GIONG-NHAU', 72);
    putDraft('SHOP/orders/September2026/08/anh_1.jpg', 'BA-BAN-GIONG-NHAU', 48);
    putDraft('SHOP/orders/September2026/08/anh_2.jpg', 'BA-BAN-GIONG-NHAU', 24);

    // Không có --collapse: giữ nguyên cả ba.
    $this->artisan('orders:dedupe-draft-images', ['--force' => true])->assertSuccessful();

    expect(Storage::disk('public')->allFiles('SHOP'))->toHaveCount(3);

    $this->artisan('orders:dedupe-draft-images', ['--force' => true, '--collapse' => true])->assertSuccessful();

    expect(Storage::disk('public')->exists('SHOP/orders/September2026/08/anh.jpg'))->toBeTrue()
        ->and(Storage::disk('public')->exists('SHOP/orders/September2026/08/anh_1.jpg'))->toBeFalse()
        ->and(Storage::disk('public')->exists('SHOP/orders/September2026/08/anh_2.jpg'))->toBeFalse();
});

it('khong dung thu muc duoc bao ve', function () {
    Storage::fake('public');

    putDraft('September2026/08/SHOP/2601AA/2601AA-01/20x30_trang_001.jpg', 'ANH-CUOI');
    putDraft('admin/logo.jpg', 'ANH-CUOI', 72);
    putDraft('delivery_proofs/bien_nhan.jpg', 'ANH-CUOI', 72);

    $this->artisan('orders:dedupe-draft-images', ['--force' => true, '--collapse' => true])->assertSuccessful();

    expect(Storage::disk('public')->exists('admin/logo.jpg'))->toBeTrue()
        ->and(Storage::disk('public')->exists('delivery_proofs/bien_nhan.jpg'))->toBeTrue();
});

it('khong dung anh nhap doc nhat (khong trung voi bat ky dau)', function () {
    Storage::fake('public');

    putDraft('SHOP/orders/September2026/08/duy_nhat.jpg', 'CHI-CO-MOT-BAN', 72);

    $this->artisan('orders:dedupe-draft-images', ['--force' => true, '--collapse' => true])->assertSuccessful();

    expect(Storage::disk('public')->exists('SHOP/orders/September2026/08/duy_nhat.jpg'))->toBeTrue();
});
