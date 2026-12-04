<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Combo "Bộ khung tự chọn" (BKTC) có giá TRỌN GÓI, thoả thuận riêng với MỘT khách.
 *
 * Ví dụ BKTC-A01: 1 ảnh 20x30 + 2 ảnh 13x18 + 2 ảnh 10x15 = 850.000đ/bộ.
 *
 * Quy tắc:
 * 1. Combo KHÔNG đụng bảng giá products. Chỉ thay thế cách tính tiền của đúng dòng đơn khớp nó.
 * 2. Khớp theo ĐÚNG MÃ KHUNG, không theo cỡ.
 * 3. Chế độ so khớp (match_mode):
 *    - strict: Khớp chính xác 100% số lượng các cỡ. Khác số lượng tính giá BKTC bình thường.
 *    - flexible: Linh hoạt thừa/thiếu:
 *       * Đủ/thừa: Áp giá combo, phần ảnh thừa tính tiền phát sinh theo giá website.
 *       * Thiếu: Nếu tổng giá lẻ > giá combo thì giữ nguyên giá combo; nếu giá lẻ <= combo thì tính giá lẻ thường.
 */
class CustomerFrameCombo extends Model
{
    use HasFactory;

    public const MAX_ITEMS = 3;

    public const MATCH_MODE_STRICT = 'strict';
    public const MATCH_MODE_FLEXIBLE = 'flexible';

    protected $fillable = [
        'user_id',
        'code',
        'name',
        'price',
        'match_mode',
        'allow_surplus',
        'max_surplus',
        'allow_shortage',
        'max_shortage',
        'is_active',
        'note',
    ];

    protected $casts = [
        'price' => 'integer',
        'allow_surplus' => 'boolean',
        'max_surplus' => 'integer',
        'allow_shortage' => 'boolean',
        'max_shortage' => 'integer',
        'is_active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CustomerFrameComboItem::class);
    }

    public function isFlexible(): bool
    {
        return ($this->match_mode ?? self::MATCH_MODE_STRICT) === self::MATCH_MODE_FLEXIBLE;
    }

    /**
     * Chữ ký của combo: "<mã SP>x<số ảnh>|…" đã sắp theo id sản phẩm.
     */
    public function signature(): string
    {
        return static::buildSignature(
            $this->items->pluck('quantity', 'product_id')->all()
        );
    }

    /**
     * Chuẩn hoá `[product_id => số ảnh]` thành chữ ký so khớp được.
     *
     * @param  array<int|string, int|string>  $photoCountsByProduct
     */
    public static function buildSignature(array $photoCountsByProduct): string
    {
        $normalized = [];

        foreach ($photoCountsByProduct as $productId => $quantity) {
            $productId = (int) $productId;
            $quantity = (int) $quantity;

            if ($productId < 1 || $quantity < 1) {
                continue;
            }

            $normalized[$productId] = ($normalized[$productId] ?? 0) + $quantity;
        }

        ksort($normalized);

        $parts = [];
        foreach ($normalized as $productId => $quantity) {
            $parts[] = $productId . 'x' . $quantity;
        }

        return implode('|', $parts);
    }

    public function totalPhotoCount(): int
    {
        return (int) $this->items->sum('quantity');
    }

    public function scopeActive($query, ?bool $isActive): mixed
    {
        if ($isActive === null) {
            return $query;
        }

        return $query->where('is_active', $isActive);
    }

    public function scopeKeywords($query, ?string $keywords): mixed
    {
        if (empty($keywords)) {
            return $query;
        }

        return $query->where(function ($builder) use ($keywords) {
            $builder->where('code', 'LIKE', "%{$keywords}%")
                ->orWhere('name', 'LIKE', "%{$keywords}%");
        });
    }
}