<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductCategory extends Model
{
    use HasFactory;

    /**
     * Tên danh mục album. Album in trên chính giấy PP như "ảnh in giấy PP", nên
     * mọi chỗ cần phân biệt album phải soi DANH MỤC, không soi tên giấy (`face_type_name`).
     */
    public const ALBUM_NAME = 'ALBUM';

    protected $fillable = [
        'code',
        'name',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'product_category_id');
    }

    /**
     * Danh mục truyền vào có phải album không (so khớp không phân biệt hoa thường).
     */
    public static function isAlbumName(?string $name): bool
    {
        return strtoupper(trim((string) $name)) === self::ALBUM_NAME;
    }

    /**
     * Chuyên mục "Bộ khung TỰ CHỌN" (BKTC) — khách tự ghép nhiều cỡ khung vào một bộ.
     *
     * Nhận `?string` cho cả mã lẫn tên để gọi được từ chỗ chỉ có snapshot chuỗi.
     *
     * ⚠️ Điều kiện phải khớp TỪNG KÝ TỰ với `OrderCreationService` — đó là nơi quyết định
     * một dòng đơn có được tính theo luật BKTC (và do đó có được so khớp combo riêng của
     * khách) hay không. Hai định nghĩa lệch nhau nghĩa là admin tạo được combo cho mã khung
     * mà engine tính tiền không coi là BKTC: combo nằm im, không khớp đơn nào, không báo lỗi.
     *
     * Điều kiện `contains 'TỰ CHỌN'` cố ý bắt luôn chuyên mục `ATC` ("Ảnh tự chọn cỡ") —
     * giữ nguyên hành vi đã có từ trước, đừng siết lại thành so bằng mã `BKTC`.
     */
    public static function isCustomFrameSetName(?string $code, ?string $name): bool
    {
        return trim((string) $code) === 'BKTC'
            || str_contains(mb_strtoupper(trim((string) $name)), 'TỰ CHỌN');
    }

    /**
     * Danh mục truyền vào có phải loại "in N bản từ cùng 1 ảnh" không.
     *
     * So khớp BẰNG chứ không `contains`: "Ảnh Bàn" và "Bộ Khung Bàn" là hai chuyên mục
     * khác nhau về cách đếm bản in.
     */
    public static function isCopyBasedName(?string $name, ?string $code = null): bool
    {
        $normalizedName = mb_strtolower(trim((string) $name));
        $normalizedCode = mb_strtoupper(trim((string) $code));

        if ($normalizedName === '' && $normalizedCode === '') {
            return false;
        }

        // Các chuyên mục bán theo bộ/quyển hoặc phụ kiện/vật tư KHÔNG tính theo số bản in ảnh:
        if (self::isAlbumName($name)
            || self::isCustomFrameSetName($code, $name)
            || $normalizedName === 'bộ khung t'
            || str_contains($normalizedName, 'khung t')
            || self::isMaterialCategory($code, $name)
            || in_array($normalizedCode, ['BK', 'BKTC', 'ALBUM', 'SỬA TỜ ALBUM', 'THEM TO ALBUM', 'CGH', 'KHUNG LẺ', 'CHÂN GIÁ ĐỂ ẢNH', 'MEKA 3LY', 'VẬT TƯ'], true)
            || in_array($normalizedName, ['bộ khung t', 'chân giá để ảnh', 'khung lẻ', 'cước gửi hàng', 'meka nguyên tấm', 'vật tư', 'sửa tờ album', 'them to album'], true)
        ) {
            return false;
        }

        // Tất cả sản phẩm in ảnh (Ảnh phóng, Ảnh bàn, Lòng trong, Chỉ ép meka, Giấy PP, Standee, LED, Kính, Cỡ lẻ...):
        // đều tính số lượng ảnh = số file upload × số bản in (ô x hình).
        return true;
    }

    /**
     * Danh mục truyền vào có phải chuyên mục "Vật tư" không.
     */
    public static function isMaterialCategory(?string $code, ?string $name): bool
    {
        $normalizedCode = mb_strtoupper(trim((string) $code));
        $normalizedName = mb_strtoupper(trim((string) $name));

        return $normalizedCode === 'VẬT TƯ'
            || $normalizedName === 'VẬT TƯ'
            || $normalizedCode === 'VAT TU'
            || $normalizedName === 'VAT TU';
    }

    public function scopeKeywords($query, ?string $keywords): mixed
    {
        if (! empty($keywords)) {
            return $query->where(function ($builder) use ($keywords) {
                $builder->where('code', 'LIKE', "%{$keywords}%")
                    ->orWhere('name', 'LIKE', "%{$keywords}%");
            });
        }

        return $query;
    }

    public function scopeActive($query, ?bool $isActive): mixed
    {
        if ($isActive === null) {
            return $query;
        }

        return $query->where('is_active', $isActive);
    }
}
