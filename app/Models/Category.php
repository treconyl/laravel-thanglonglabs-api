<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'image',
        'content',
        'status',
        'meta_title',
        'meta_description',
        'meta_keywords',
        'user_id',
    ];

    /**
     * Mối quan hệ giữa Category và Post (Một Category có nhiều Post)
     */
    public function posts()
    {
        return $this->hasMany(Post::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function scopeKeywords($query, $keywords)
    {
        if ($keywords) {
            return $query->where('name', 'LIKE', "%$keywords%");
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
