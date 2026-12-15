<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AiUsageLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'provider', 'model', 'task_type', 'subject_type', 'subject_id', 'input_tokens', 'output_tokens', 'cost_usd', 'estimated_usd',
        'latency_ms', 'status', 'fallback_reason', 'error', 'prompt_version', 'reservation_id',
    ];

    protected $casts = ['cost_usd' => 'float', 'estimated_usd' => 'float'];

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
