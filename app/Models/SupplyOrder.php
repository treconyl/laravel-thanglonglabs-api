<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SupplyOrder extends Model
{
    use HasFactory;

    protected $table = 'supply_orders';

    protected $fillable = [
        'order_date',
        'department',
        'items',
        'status',
        'created_by_user_id',
        'created_by_name',
        'submitted_at',
        'received_by_user_id',
        'received_by_name',
        'received_at',
    ];

    protected $casts = [
        'items' => 'array',
        'order_date' => 'date:Y-m-d',
        'submitted_at' => 'datetime',
        'received_at' => 'datetime',
    ];
}
