<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderA5PrintLog extends Model
{
    use HasFactory;

    protected $table = 'order_a5_print_logs';

    protected $fillable = [
        'order_id',
        'order_code',
        'user_id',
        'user_name',
        'username',
        'action_type',
        'print_type',
        'package_count',
        'slip_count',
        'slips_printed',
        'printer_name',
        'note',
    ];

    protected $casts = [
        'slips_printed' => 'array',
        'package_count' => 'integer',
        'slip_count' => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
