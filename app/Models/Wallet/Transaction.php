<?php

namespace App\Models\Wallet;

use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    protected $table = 'transactions';

    protected $fillable = [
        'user_id',
        'type',
        'status',
        'amount',
        'currency',
        'provider',
        'reference',
        'metadata',
        'note',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'metadata' => 'array',
    ];
}
