<?php

namespace App\Models;

use App\Enums\EnrichmentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebsiteEnrichment extends Model
{
    protected $fillable = [
        'company_id', 'status', 'queued_urls', 'visited_urls', 'pages_fetched', 'findings', 'attempts', 'available_at',
        'locked_until', 'last_error', 'summary', 'requested_by', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'status' => EnrichmentStatus::class,
        'queued_urls' => 'array',
        'visited_urls' => 'array',
        'findings' => 'array',
        'summary' => 'array',
        'available_at' => 'datetime',
        'locked_until' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [EnrichmentStatus::Queued, EnrichmentStatus::Running], true);
    }
}
