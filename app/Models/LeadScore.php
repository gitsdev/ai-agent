<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeadScore extends Model
{
    protected $fillable = [
        'company_id', 'total', 'criteria', 'weights', 'suitability', 'requirements', 'challenges', 'recommended_service', 'reasoning',
        'outreach_angle', 'facts', 'assumptions', 'source_urls', 'task_type', 'provider', 'model', 'prompt_version', 'ai_usage_log_id', 'is_current',
    ];

    protected $casts = [
        'criteria' => 'array', 'weights' => 'array', 'requirements' => 'array', 'challenges' => 'array',
        'facts' => 'array', 'assumptions' => 'array', 'source_urls' => 'array', 'is_current' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
