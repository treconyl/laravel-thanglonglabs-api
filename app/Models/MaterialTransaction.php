<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialTransaction extends Model
{
    use HasFactory;

    protected $table = 'material_transactions';

    protected $fillable = [
        'material_id',
        'precut_frame_id',
        'type',
        'quantity',
        'before_stock',
        'after_stock',
        'unit',
        'supplier',
        'transaction_date',
        'source_type',
        'source_id',
        'reference_code',
        'unit_price',
        'total_price',
        'created_by',
        'creator_name',
        'notes',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'before_stock' => 'decimal:3',
        'after_stock' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'total_price' => 'decimal:2',
        'transaction_date' => 'datetime',
    ];

    public const TYPE_IMPORT = 'import';                     // Nhập kho

    public const TYPE_CONSUMPTION = 'consumption';           // Xuất theo đơn

    public const TYPE_MANUAL_EXPORT = 'manual_export';       // Xuất thủ công

    public const TYPE_RETURN = 'return';                     // Hoàn kho

    public const TYPE_ADJUST_INCREASE = 'adjust_increase';   // Điều chỉnh tăng

    public const TYPE_ADJUST_DECREASE = 'adjust_decrease';   // Điều chỉnh giảm

    public const TYPE_PRECUT_STORE = 'precut_store';         // Cất kho khung cắt sẵn

    public const TYPE_PRECUT_USE = 'precut_use';             // Dùng khung cắt sẵn

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    public function precutFrame(): BelongsTo
    {
        return $this->belongsTo(PrecutFrame::class, 'precut_frame_id');
    }
}
