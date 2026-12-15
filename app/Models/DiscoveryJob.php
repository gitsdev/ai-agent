<?php

namespace App\Models;

use App\Enums\DiscoveryJobStatus;
use App\Enums\DiscoveryTaskStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiscoveryJob extends Model
{
    protected $fillable = [
        'lead_list_id', 'status', 'total_tasks', 'completed_tasks', 'failed_tasks', 'companies_found', 'companies_created',
        'companies_matched', 'companies_skipped', 'contacts_created', 'last_error', 'notes', 'started_by',
        'last_activity_at', 'completed_at',
    ];

    protected $casts = [
        'status' => DiscoveryJobStatus::class,
        'notes' => 'array',
        'last_activity_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function leadList(): BelongsTo
    {
        return $this->belongsTo(LeadList::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(DiscoveryTask::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(DiscoveryResult::class);
    }

    public function pendingTasksCount(): int
    {
        return $this->tasks()->whereIn('status', [DiscoveryTaskStatus::Queued->value, DiscoveryTaskStatus::Running->value])->count();
    }

    public function progressPercent(): int
    {
        if ($this->total_tasks === 0) {
            return $this->isActive() ? 0 : 100;
        }
        $finished = $this->total_tasks - $this->pendingTasksCount();   // done, failed and skipped

        return (int) min(100, floor($finished * 100 / $this->total_tasks));
    }

    public function isActive(): bool
    {
        return in_array($this->status, [DiscoveryJobStatus::Running, DiscoveryJobStatus::Paused], true);
    }
}
