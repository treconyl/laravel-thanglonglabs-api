<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FrameCutRule extends Model
{
    use HasFactory;

    protected $table = 'frame_cut_rules';

    protected $fillable = [
        'frame_profile_id',
        'rule_name',
        'bar_length_cm',
        'consumed_length_cm',
        'scrap_length_cm',
        'scrap_action',
        'priority',
        'is_active',
    ];

    protected $casts = [
        'bar_length_cm' => 'decimal:2',
        'consumed_length_cm' => 'decimal:2',
        'scrap_length_cm' => 'decimal:2',
        'is_active' => 'boolean',
        'priority' => 'integer',
    ];

    public const SCRAP_DISCARD = 'discard';
    public const SCRAP_STORE_PRECUT = 'store_precut';

    public function profile(): BelongsTo
    {
        return $this->belongsTo(FrameProfile::class, 'frame_profile_id');
    }

    public function outputs(): HasMany
    {
        return $this->hasMany(FrameCutOutput::class, 'frame_cut_rule_id');
    }
}
