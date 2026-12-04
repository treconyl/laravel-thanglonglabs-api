<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Một dòng của combo: MỘT mã khung BKTC và số ảnh của mã đó trong một bộ.
 *
 * `quantity` là số ẢNH, không phải số bộ — số bộ nằm ở `order_items.quantity` và nhân
 * lên sau khi combo đã khớp.
 */
class CustomerFrameComboItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_frame_combo_id',
        'product_id',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'integer',
    ];

    public function combo(): BelongsTo
    {
        return $this->belongsTo(CustomerFrameCombo::class, 'customer_frame_combo_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
