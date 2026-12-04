<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Điều chỉnh giá riêng theo cặp KHÁCH ↔ SẢN PHẨM.
 *
 * Bốn kiểu (khách chốt 2026-09-05) — một cặp khách/sản phẩm chỉ có MỘT bản ghi, tức
 * hoặc GIẢM hoặc TĂNG, không đồng thời (ràng buộc `customer_product_discount_unique`):
 *
 *   percent      — Giảm %
 *   fixed        — Giảm VND
 *   add_percent  — Tăng %
 *   add_fixed    — Tăng giá trị (VND)
 *
 * ⚠️ Vì sao tên là `add_*` chứ không phải `increase_*`/`surcharge_*`: cột
 * `order_items.discount_type` là **VARCHAR(16)**. `increase_percent` dài đúng 16 ký tự
 * (không còn biên an toàn) và `surcharge_percent` dài 17 — bị cắt cụt ÂM THẦM ở chế độ
 * non-strict, tức snapshot loại điều chỉnh trên đơn sẽ sai mà không ai biết.
 *
 * ⚠️ `calculateDiscountAmount()` CỐ Ý trả 0 cho hai kiểu TĂNG. Nhiều nơi hạ nguồn gọi
 * hàm này rồi TRỪ thẳng vào tiền; nếu nó trả về độ lớn của khoản tăng thì một khoản
 * cộng sẽ bị trừ đi — sai gấp đôi và im lặng. Khoản tăng có hàm riêng
 * `calculateIncreaseAmount()`, nơi gọi phải chủ động cộng.
 */
class CustomerProductDiscount extends Model
{
    use HasFactory;

    public const TYPE_PERCENT = 'percent';

    public const TYPE_FIXED = 'fixed';

    public const TYPE_ADD_PERCENT = 'add_percent';

    public const TYPE_ADD_FIXED = 'add_fixed';

    /** Toàn bộ kiểu hợp lệ — dùng cho `Rule::in()` ở các FormRequest. */
    public const TYPES = [
        self::TYPE_PERCENT,
        self::TYPE_FIXED,
        self::TYPE_ADD_PERCENT,
        self::TYPE_ADD_FIXED,
    ];

    /** Kiểu CỘNG thêm tiền (ngược chiều với chiết khấu). */
    public const INCREASE_TYPES = [
        self::TYPE_ADD_PERCENT,
        self::TYPE_ADD_FIXED,
    ];

    /** Kiểu tính theo phần trăm (giá trị 0-100), phân biệt với kiểu tiền mặt. */
    public const PERCENT_TYPES = [
        self::TYPE_PERCENT,
        self::TYPE_ADD_PERCENT,
    ];

    protected $fillable = [
        'user_id',
        'product_id',
        'discount_type',
        'discount_value',
        'note',
    ];

    protected $casts = [
        'discount_value' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Kiểu này CỘNG tiền hay TRỪ tiền.
     *
     * Nhận `?string` để hạ nguồn tra được từ snapshot `order_items.discount_type`
     * (đơn cũ có thể null) mà không phải dựng lại model.
     */
    public static function typeIsIncrease(?string $type): bool
    {
        return in_array((string) $type, self::INCREASE_TYPES, true);
    }

    public static function typeIsPercent(?string $type): bool
    {
        return in_array((string) $type, self::PERCENT_TYPES, true);
    }

    public function isIncrease(): bool
    {
        return self::typeIsIncrease($this->discount_type);
    }

    /**
     * Tiền GIẢM trên một đơn vị giá. Trả 0 với mọi kiểu TĂNG (xem docblock lớp).
     *
     * Kiểu `fixed` kẹp về `$basePrice`: giảm tiền mặt không bao giờ được vượt quá
     * chính đơn giá, nếu không dòng hàng ra số âm và kế toán trả 422.
     */
    public function calculateDiscountAmount(int $basePrice): int
    {
        if ($this->isIncrease()) {
            return 0;
        }

        if ($basePrice <= 0 || $this->discount_value <= 0) {
            return 0;
        }

        if ($this->discount_type === self::TYPE_PERCENT) {
            $percent = min(100, (int) $this->discount_value);

            return (int) floor($basePrice * $percent / 100);
        }

        return min((int) $this->discount_value, $basePrice);
    }

    /**
     * Tiền TĂNG trên một đơn vị giá. Trả 0 với mọi kiểu GIẢM.
     *
     * KHÔNG kẹp trần cho `add_fixed`: khoản cộng không có ngưỡng tự nhiên nào (không
     * như chiết khấu, vốn phải dừng ở đơn giá để dòng hàng không âm). `add_percent`
     * vẫn kẹp 100 cho khớp giới hạn `max:100` ở FormRequest.
     */
    public function calculateIncreaseAmount(int $basePrice): int
    {
        if (! $this->isIncrease()) {
            return 0;
        }

        if ($basePrice <= 0 || $this->discount_value <= 0) {
            return 0;
        }

        if ($this->discount_type === self::TYPE_ADD_PERCENT) {
            $percent = min(100, (int) $this->discount_value);

            return (int) floor($basePrice * $percent / 100);
        }

        return (int) $this->discount_value;
    }
}
