<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FrameCutOutput extends Model
{
    use HasFactory;

    protected $table = 'frame_cut_outputs';

    protected $fillable = [
        'frame_cut_rule_id',
        'width_cm',
        'height_cm',
        'quantity',
    ];

    protected $casts = [
        'width_cm' => 'decimal:2',
        'height_cm' => 'decimal:2',
        'quantity' => 'integer',
    ];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(FrameCutRule::class, 'frame_cut_rule_id');
    }
}
