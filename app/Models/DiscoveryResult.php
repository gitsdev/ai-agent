<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscoveryResult extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['discovery_job_id', 'discovery_task_id', 'company_id', 'outcome', 'name', 'source_url', 'message', 'raw'];

    protected $casts = ['raw' => 'array'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
