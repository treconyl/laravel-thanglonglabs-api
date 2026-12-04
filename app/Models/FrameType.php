<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FrameType extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'image',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'frame_type_id');
    }

    public function scopeKeywords($query, ?string $keywords): mixed
    {
        if (! empty($keywords)) {
            return $query->where(function ($builder) use ($keywords) {
                $builder->where('code', 'LIKE', "%{$keywords}%")
                    ->orWhere('name', 'LIKE', "%{$keywords}%");
            });
        }

        return $query;
    }

    public function scopeActive($query, ?bool $isActive): mixed
    {
        if ($isActive === null) {
            return $query;
        }

        return $query->where('is_active', $isActive);
    }
}
