<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PrecutFrame extends Model
{
    use HasFactory;

    protected $table = 'precut_frames';

    protected $fillable = [
        'material_id',
        'frame_profile_id',
        'width_cm',
        'height_cm',
        'current_stock',
        'notes',
    ];

    protected $casts = [
        'width_cm' => 'decimal:2',
        'height_cm' => 'decimal:2',
        'current_stock' => 'integer',
    ];

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    public function frameProfile(): BelongsTo
    {
        return $this->belongsTo(FrameProfile::class, 'frame_profile_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(MaterialTransaction::class, 'precut_frame_id');
    }

    public function getSizeKeyAttribute(): string
    {
        return sprintf('%dx%d', (int) $this->width_cm, (int) $this->height_cm);
    }
}
