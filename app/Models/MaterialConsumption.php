<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialConsumption extends Model
{
    use HasFactory;

    protected $table = 'material_consumptions';

    protected $fillable = [
        'order_id',
        'order_item_id',
        'material_id',
        'type',
        'quantity',
        'unit',
        'details',
        'status',
        'confirmed_at',
        'confirmed_by',
        'transaction_id',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'details' => 'array',
        'confirmed_at' => 'datetime',
    ];

    public const TYPE_ESTIMATED = 'estimated';

    public const TYPE_ACTUAL = 'actual';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_CANCELLED = 'cancelled';

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(MaterialTransaction::class, 'transaction_id');
    }
}
