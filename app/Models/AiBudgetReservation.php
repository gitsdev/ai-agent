<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiBudgetReservation extends Model
{
    public const RESERVED = 'reserved';

    public const COMMITTED = 'committed';

    public const RELEASED = 'released';

    public const EXPIRED = 'expired';

    protected $fillable = ['provider', 'budget_date', 'task_type', 'model', 'estimated_usd', 'actual_usd', 'status', 'expires_at', 'settled_at'];

    protected $casts = [
        'budget_date' => 'date',
        'estimated_usd' => 'float',
        'actual_usd' => 'float',
        'expires_at' => 'datetime',
        'settled_at' => 'datetime',
    ];
}
