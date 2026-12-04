<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FrameScrap extends Model
{
    use HasFactory;

    protected $table = 'frame_scraps';

    protected $fillable = [
        'material_id',
        'frame_profile_id',
        'length_cm',
        'quantity',
        'total_length_cm',
        'source_order_id',
        'status',
        'notes',
    ];

    protected $casts = [
        'length_cm' => 'decimal:2',
        'quantity' => 'integer',
        'total_length_cm' => 'decimal:2',
    ];

    public const STATUS_AVAILABLE = 'available';
    public const STATUS_USED = 'used';
    public const STATUS_DISCARDED = 'discarded';

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(FrameProfile::class, 'frame_profile_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'source_order_id');
    }
}
