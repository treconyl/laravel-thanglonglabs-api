<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItemPhoto extends Model
{
    use HasFactory;

    protected $table = 'order_item_photos';

    protected $fillable = [
        'order_item_id',
        'code',
        'group_qr_payload',
        'sequence',
        'filename',
        'image_fingerprint',
        'image_embedding',
        'recognition_generated_at',
        'scanned_at',
        'scanned_by_id',
    ];

    protected $casts = [
        'sequence' => 'integer',
        'image_embedding' => 'array',
        'recognition_generated_at' => 'datetime',
        'scanned_at' => 'datetime',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }
}
