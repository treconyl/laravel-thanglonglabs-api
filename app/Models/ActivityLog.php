<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    use HasFactory;

    protected $table = 'activity_logs';

    protected $fillable = [
        'user_id',
        'performed_by_id',
        'action',
        'action_type',
        'status',
        'description',
        'metadata',
        'ip',
        'performed_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'performed_at' => 'datetime',
    ];

    public const ACTION_NOTE = 'note';

    public const STATUS_COMPLETED = 'completed';

    // Scopes
    public function scopeKeywords($query, ?string $keywords)
    {
        if ($keywords) {
            $query->where(function ($q) use ($keywords) {
                $q->whereLike('action', "%{$keywords}%")
                    ->orWhereLike('description', "%{$keywords}%");
            });
        }

        return $query;
    }

    public function scopeStatus($query, ?string $status)
    {
        if ($status) {
            $query->where('status', $status);
        }

        return $query;
    }

    public function scopeDateRange($query, ?string $start, ?string $end)
    {
        if ($start) {
            $query->whereDate('performed_at', '>=', $start);
        }
        if ($end) {
            $query->whereDate('performed_at', '<=', $end);
        }

        return $query;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
