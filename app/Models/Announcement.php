<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    use HasFactory;

    const STATUS_ACTIVE = true;

    const STATUS_INACTIVE = false;

    protected $fillable = [
        'title',
        'slug',
        'content',
        'image',
        'is_active',
        'is_pinned',
        'show_popup',
        'published_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_pinned' => 'boolean',
        'show_popup' => 'boolean',
        'published_at' => 'datetime',
    ];

    public function scopeKeywords($query, $keywords)
    {
        if ($keywords) {
            return $query->where(function ($q) use ($keywords) {
                $q->whereLike('title', "%{$keywords}%")
                    ->orWhereLike('content', "%{$keywords}%");
            });
        }

        return $query;
    }

    public function scopeStatus($query, $status)
    {
        if ($status === 'active') {
            return $query->where('is_active', true);
        }
        if ($status === 'inactive') {
            return $query->where('is_active', false);
        }

        return $query;
    }

    public function scopeDate($query, $start_date, $end_date)
    {
        if ($start_date && $end_date) {
            return $query->whereBetween('created_at', [$start_date, $end_date]);
        } elseif ($start_date) {
            return $query->where('created_at', '>=', $start_date);
        } elseif ($end_date) {
            return $query->where('created_at', '<=', $end_date);
        }

        return $query;
    }
}
