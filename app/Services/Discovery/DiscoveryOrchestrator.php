<?php

namespace App\Services\Discovery;

use App\Enums\DiscoveryJobStatus;
use App\Enums\DiscoveryTaskStatus;
use App\Models\DataSource;
use App\Models\DiscoveryJob;
use App\Models\LeadList;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Creates discovery jobs from lead-list criteria and controls their lifecycle (PRD §4.4, §14.2). */
class DiscoveryOrchestrator
{
    public function __construct(
        private readonly AdapterRegistry $adapters,
        private readonly ActivityLogger $audit,
    ) {}

    /** Start discovery for a list, or resume its active job. */
    public function start(LeadList $list, ?int $userId = null): DiscoveryJob
    {
        $active = $list->discoveryJobs()->whereIn('status', [DiscoveryJobStatus::Running->value, DiscoveryJobStatus::Paused->value])->first();
        if ($active) {
            return $this->resume($active);
        }

        $criteria = $list->criteria()->with('category')->firstOrFail();

        return DB::transaction(function () use ($list, $criteria, $userId) {
            $job = DiscoveryJob::create([
                'lead_list_id' => $list->id,
                'status' => DiscoveryJobStatus::Running,
                'started_by' => $userId,
                'total_tasks' => 0,
                'last_activity_at' => now(),
            ]);

            $notes = [];
            $sources = DataSource::usable()->whereIn('adapter', array_keys(AdapterRegistry::ADAPTERS))->orderBy('id')->get();
            foreach ($sources as $source) {
                if ($source->adapter === 'user_url') {
                    continue; // handled below with the list's own URLs
                }
                $adapter = $this->adapters->get($source->adapter);
                if ($reason = $adapter->unsupportedReason($criteria, $source)) {
                    $notes[] = "{$source->name}: {$reason}";

                    continue;
                }
                $this->queue($job, $source, $adapter->key(), $adapter->seed($criteria, $source));
            }

            if (! empty($criteria->source_urls)) {
                $source = DataSource::system(DataSource::USER_URLS);
                $this->queue($job, $source, 'user_url', $this->adapters->get('user_url')->seed($criteria, $source));
            }

            $disabled = DataSource::where('is_system', false)->where(fn ($q) => $q->where('is_enabled', false)->orWhere('permission_status', '!=', 'approved'))->count();
            if ($disabled) {
                $notes[] = "{$disabled} registered source(s) are not approved and enabled, so they were not used.";
            }

            $job->update(['notes' => $notes ?: null]);
            if ((int) $job->total_tasks === 0) {
                $job->update(['status' => DiscoveryJobStatus::Completed, 'completed_at' => now(),
                    'last_error' => 'No approved, enabled source can serve this list\'s criteria.']);
            }
            $this->audit->log('discovery.started', $job, ['lead_list_id' => $list->id, 'tasks' => $job->total_tasks], $userId);

            return $job->refresh();
        });
    }

    /**
     * Insert tasks, ignoring duplicates within the job.
     *
     * @param  list<TaskSpec>  $specs
     */
    public function queue(DiscoveryJob $job, DataSource $source, string $adapter, array $specs, ?\DateTimeInterface $availableAt = null): int
    {
        if (! $specs) {
            return 0;
        }
        $now = now();
        $rows = array_map(fn (TaskSpec $s) => [
            'discovery_job_id' => $job->id,
            'data_source_id' => $source->id,
            'adapter' => $adapter,
            'type' => $s->type,
            'payload' => json_encode($s->payload),
            'url' => $s->url ? mb_substr($s->url, 0, 1000) : null,
            'dedupe_hash' => $s->hash($adapter, $source->id),
            'status' => DiscoveryTaskStatus::Queued->value,
            'available_at' => $availableAt ?? $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $specs);

        $inserted = DB::table('discovery_tasks')->insertOrIgnore($rows);
        if ($inserted) {
            DiscoveryJob::whereKey($job->id)->increment('total_tasks', $inserted);
            $job->total_tasks += $inserted;
        }

        return $inserted;
    }

    public function pause(DiscoveryJob $job): DiscoveryJob
    {
        if ($job->status === DiscoveryJobStatus::Running) {
            $job->update(['status' => DiscoveryJobStatus::Paused]);
            $this->audit->log('discovery.paused', $job);
        }

        return $job;
    }

    public function resume(DiscoveryJob $job): DiscoveryJob
    {
        if ($job->status === DiscoveryJobStatus::Paused) {
            $job->update(['status' => DiscoveryJobStatus::Running, 'last_activity_at' => now()]);
            $this->audit->log('discovery.resumed', $job);
        }

        return $job;
    }

    public function cancel(DiscoveryJob $job): DiscoveryJob
    {
        if ($job->isActive()) {
            DB::transaction(function () use ($job) {
                $job->tasks()->where('status', DiscoveryTaskStatus::Queued->value)
                    ->update(['status' => DiscoveryTaskStatus::Skipped->value, 'last_error' => 'Job cancelled', 'finished_at' => now()]);
                $job->update(['status' => DiscoveryJobStatus::Cancelled, 'completed_at' => now()]);
            });
            $this->audit->log('discovery.cancelled', $job);
        }

        return $job;
    }

    /** Pause/resume/cancel follow the lead list's own status (PRD §3: pause and restart lists). */
    public function syncWithList(LeadList $list, ?int $userId = null): void
    {
        $job = $list->discoveryJobs()->whereIn('status', [DiscoveryJobStatus::Running->value, DiscoveryJobStatus::Paused->value])->first();
        match ($list->status->value) {
            'active' => $this->start($list, $userId),
            'paused' => $job && $this->pause($job),
            'completed' => $job && $this->cancel($job),
            default => null,
        };
    }
}
