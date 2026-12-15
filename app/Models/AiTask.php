<?php

namespace App\Models;

use App\Enums\AiTaskStatus;
use App\Enums\AiTaskType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiTask extends Model
{
    protected $fillable = ['company_id', 'task_type', 'status', 'context', 'attempts', 'available_at', 'locked_until', 'last_error', 'provider', 'requested_by', 'finished_at'];

    protected $casts = [
        'task_type' => AiTaskType::class,
        'status' => AiTaskStatus::class,
        'context' => 'array',
        'available_at' => 'datetime',
        'locked_until' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isPending(): bool
    {
        return in_array($this->status, [AiTaskStatus::Queued, AiTaskStatus::Running, AiTaskStatus::AwaitingBudget], true);
    }
}
