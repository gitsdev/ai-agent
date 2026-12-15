<?php

namespace App\Models;

use App\Enums\DiscoveryTaskStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscoveryTask extends Model
{
    protected $fillable = [
        'discovery_job_id', 'data_source_id', 'adapter', 'type', 'payload', 'url', 'dedupe_hash', 'status', 'attempts',
        'available_at', 'locked_until', 'results_count', 'last_error', 'finished_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'status' => DiscoveryTaskStatus::class,
        'available_at' => 'datetime',
        'locked_until' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function job(): BelongsTo
    {
        return $this->belongsTo(DiscoveryJob::class, 'discovery_job_id');
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }
}
