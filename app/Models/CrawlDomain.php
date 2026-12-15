<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrawlDomain extends Model
{
    protected $fillable = ['domain', 'robots_txt', 'robots_state', 'robots_fetched_at', 'next_allowed_at', 'pages_date', 'pages_today'];

    protected $casts = [
        'robots_fetched_at' => 'datetime',
        'next_allowed_at' => 'datetime',
        'pages_date' => 'date',
    ];
}
