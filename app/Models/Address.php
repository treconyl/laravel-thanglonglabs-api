<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Address extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id',
        'name',
        'phone',
        'address_type',
        'address_line',
        'image',
        'province',
        'postal_code',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeKeywords(Builder $query, ?string $keywords): Builder
    {
        if (! empty($keywords)) {
            return $query->where(function (Builder $sub) use ($keywords) {
                $sub->whereLike('name', "%{$keywords}%")
                    ->orWhere('phone', 'like', "%{$keywords}%")
                    ->orWhereLike('address_line', "%{$keywords}%")
                    ->orWhereLike('province', "%{$keywords}%");
            });
        }

        return $query;
    }

    public function scopeDate(Builder $query, ?string $startDate, ?string $endDate): Builder
    {
        if ($startDate && $endDate) {
            return $query->whereBetween('created_at', [$startDate, $endDate]);
        }

        if ($startDate) {
            return $query->where('created_at', '>=', $startDate);
        }

        if ($endDate) {
            return $query->where('created_at', '<=', $endDate);
        }

        return $query;
    }
}
