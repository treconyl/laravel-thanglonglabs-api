<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FrameProfile extends Model
{
    use HasFactory;

    protected $table = 'frame_profiles';

    protected $fillable = [
        'material_id',
        'frame_type_id',
        'code',
        'name',
        'standard_bar_length_cm',
        'blade_cut_loss_cm',
        'is_active',
    ];

    protected $casts = [
        'standard_bar_length_cm' => 'decimal:2',
        'blade_cut_loss_cm' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    public function frameType(): BelongsTo
    {
        return $this->belongsTo(FrameType::class, 'frame_type_id');
    }

    public function cutRules(): HasMany
    {
        return $this->hasMany(FrameCutRule::class, 'frame_profile_id')->orderByDesc('priority');
    }
}
