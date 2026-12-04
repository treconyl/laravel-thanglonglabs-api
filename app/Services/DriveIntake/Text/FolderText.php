<?php

namespace App\Services\DriveIntake\Text;

use Illuminate\Support\Str;

/**
 * Chuẩn hoá chuỗi cho khâu khớp mờ tên thư mục.
 *
 * Dùng `Str::ascii()` thay cho `Normalizer` + `\p{Mn}`: đã đối chiếu trên đúng các
 * tên chiều thật trong DB ('AL5 Đen', 'Ảnh Điện', 'Viền Nhôm Đen', 'Hợp Kim',
 * 'chân sắt', 'KHÔNG KHUNG', 'Bìa Da Trơn', '4K Mờ (~Gỗ Lụa)') — kết quả GIỐNG HỆT,
 * kể cả bước đ→d. `Str::ascii` đã có tiền lệ trong repo
 * (`app/Jobs/ProcessOrderImages.php:308,378`) và chính là thứ `Str::slug()` dùng,
 * tức thứ đã quyết định đường dẫn lưu ảnh.
 *
 * ⚠️ `Str::ascii()` XOÁ HẲN ký tự '×' (U+00D7): '60×90' → '6090'. Vì vậy regex
 * kích thước BẮT BUỘC chạy trên chuỗi GỐC, không chạy trên bản đã `fold()`.
 */
final class FolderText
{
    private const NOISE_PUNCTUATION_PATTERN = '/[\s_.\-()[\]{},;:!?"\'`~@#$%^&*|\\\\\/]+/u';

    private const TOKEN_SPLIT_PATTERN = '/[\s_.\-()[\]{},;:!?"\'`~@#$%^&*|\\\\\/+=]+/u';

    /**
     * Bỏ dấu → thường hoá → lọc ký tự thừa (., -, (), []...) → trim → gộp khoảng trắng liên tiếp.
     */
    public static function fold(string $value): string
    {
        $ascii = mb_strtolower(Str::ascii($value), 'UTF-8');
        $cleaned = (string) preg_replace(self::NOISE_PUNCTUATION_PATTERN, ' ', $ascii);

        return (string) preg_replace('/\s+/u', ' ', trim($cleaned));
    }

    /**
     * Bản `fold()` đã bỏ hết ký tự phân tách, để 'Bìa Da Trơn' và 'bia_da_tron'
     * quy về cùng một chuỗi.
     */
    public static function compress(string $value): string
    {
        return (string) preg_replace(self::TOKEN_SPLIT_PATTERN, '', self::fold($value));
    }

    /**
     * Tách token trên bản đã `fold()`.
     *
     * @return array<int,string>
     */
    public static function tokens(string $value): array
    {
        $parts = preg_split(self::TOKEN_SPLIT_PATTERN, self::fold($value), -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [] : $parts;
    }
}
