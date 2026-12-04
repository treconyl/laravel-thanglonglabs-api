<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    use HasFactory;

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'user_id',
        'subject',
        'title',
        'description',
        'status',
        'priority',
        'attachments',
    ];

    protected $casts = [
        'attachments' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeKeywords($query, $keywords)
    {
        if ($keywords) {
            return $query->where(function ($q) use ($keywords) {
                $q->whereLike('title', "%{$keywords}%")
                    ->orWhereLike('subject', "%{$keywords}%");
            });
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
