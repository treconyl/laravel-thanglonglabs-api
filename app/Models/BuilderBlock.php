<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BuilderBlock extends Model
{
    use HasFactory;

    protected $fillable = [
        'builder_id',
        'parent_id',
        'title',
        'slug',
        'block_type',
        'content',
        'media',
        'settings',
        'status',
        'target',
        'sort_order',
    ];

    protected $casts = [
        'content' => 'array',
        'media' => 'array',
        'settings' => 'array',
    ];

    public function builder(): BelongsTo
    {
        return $this->belongsTo(Builder::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order');
    }

    public function childrenRecursive(): HasMany
    {
        return $this->children()->with('childrenRecursive');
    }
}
