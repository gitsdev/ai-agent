<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiDailyBudget extends Model
{
    protected $fillable = ['provider', 'budget_date', 'limit_usd', 'reserved_usd', 'spent_usd'];

    protected $casts = [
        'budget_date' => 'date',
        'limit_usd' => 'float',
        'reserved_usd' => 'float',
        'spent_usd' => 'float',
    ];

    public function remaining(): float
    {
        return max(0.0, round($this->limit_usd - $this->spent_usd - $this->reserved_usd, 6));
    }
}
