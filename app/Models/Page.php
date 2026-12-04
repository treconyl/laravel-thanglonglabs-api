<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Page extends Model
{
    use HasFactory;

    protected $table = 'pages';

    const DRAFT = 'draft';

    const PUBLISHED = 'published';

    const ARCHIVED = 'archived';

    protected $fillable = [
        'user_id',
        'title',
        'slug',
        'description',
        'body',
        'published_at',
        'status',
        'meta_title',
        'meta_description',
        'meta_keywords',
    ];

    protected $casts = [
        'published_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id', 'id');
    }

    public function scopeKeywords($query, $keywords)
    {
        if ($keywords) {
            return $query->whereLike('title', "%$keywords%");
        }

        return $query;
    }

    public function scopeStatus($query, $status)
    {
        if ($status) {
            return $query->where('status', $status);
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
