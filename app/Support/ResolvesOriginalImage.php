<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

trait ResolvesOriginalImage
{
    /**
     * Tìm ảnh gốc full-res nằm cạnh một file `_preview.webp`.
     *
     * Khớp CHÍNH XÁC phần tên (đã bỏ đuôi), KHÔNG phải "bắt đầu bằng". Khách tải
     * trùng tên `1.jpg` lần nữa thì `OrderImageUploadService::store()` dedupe thành
     * `1_1.jpg` — mà `1_1` cũng bắt đầu bằng `1`, nên khớp lỏng trả về file ĐẦU TIÊN
     * `Storage::files()` liệt kê, thứ tự không đảm bảo. Hỏng theo kiểu không ai thấy
     * được: `moveOrderItemImages()` chép ảnh của lần tải khác vào thư mục đơn dưới
     * đúng tên chuẩn, xưởng in ra ảnh sai mà mọi thứ trông vẫn khớp nhau.
     *
     * Quét đĩa 2026-08-20: 79 preview đang có nhiều hơn một ứng viên khớp lỏng, TẤT CẢ
     * nằm ở thư mục nháp — đúng chỗ hàm này được gọi lúc tạo đơn. Cùng lần quét đó,
     * 0 trường hợp khớp lỏng ra kết quả mà khớp chính xác không ra, nên siết lại
     * không bỏ sót ảnh gốc nào đang có trên đĩa.
     *
     * Quy ước đặt tên ở cả hai nơi đều hợp với khớp chính xác:
     * - lúc upload: `{base}.{ext}` ↔ `{base}_preview.webp`;
     * - trong thư mục đơn: phần tên `{cỡ}_{chất liệu}_{001|ANH-BIA}[_x{số bản}]` dùng
     *   chung cho cả ảnh gốc lẫn preview, chỉ khác đuôi file.
     */
    protected function resolveOriginalPathFromPreview(string $previewPath): ?string
    {
        $previewFilename = basename($previewPath);

        if (! str_ends_with($previewFilename, '_preview.webp')) {
            return null;
        }

        $baseNameWithoutPreview = substr($previewFilename, 0, -strlen('_preview.webp'));

        foreach (Storage::disk('public')->files(dirname($previewPath)) as $file) {
            $filename = basename($file);

            if (str_ends_with($filename, '_preview.webp')) {
                continue;
            }

            if (pathinfo($filename, PATHINFO_FILENAME) === $baseNameWithoutPreview) {
                return $file;
            }
        }

        return null;
    }
}
