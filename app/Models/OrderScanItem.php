<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderScanItem extends Model
{
    use HasFactory;

    protected $table = 'order_scan_items';

    protected $fillable = [
        'order_id',
        'order_item_photo_id',
        'user_id',
        'scanned_at',
    ];

    protected $casts = [
        'scanned_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(OrderItemPhoto::class, 'order_item_photo_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
