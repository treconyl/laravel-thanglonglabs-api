<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Builder extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'status',
        'thumbnail',
        'options',
        'published_at',
    ];

    protected $casts = [
        'options' => 'array',
        'published_at' => 'datetime',
    ];

    /**
     * Root level blocks (no parent)
     */
    public function blocks(): HasMany
    {
        return $this->hasMany(BuilderBlock::class)
            ->whereNull('parent_id')
            ->with('childrenRecursive')
            ->orderBy('sort_order');
    }

    public function scopeKeywords(EloquentBuilder $query, ?string $keywords): EloquentBuilder
    {
        if (! empty($keywords)) {
            $query->where(function ($subQuery) use ($keywords) {
                $subQuery->whereLike('name', "%{$keywords}%")
                    ->orWhereLike('slug', "%{$keywords}%")
                    ->orWhereLike('description', "%{$keywords}%");
            });
        }

        return $query;
    }
}
