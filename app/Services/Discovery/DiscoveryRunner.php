<?php

namespace App\Services\Discovery;

use App\Enums\DiscoveryJobStatus;
use App\Enums\DiscoveryTaskStatus;
use App\Enums\MembershipStatus;
use App\Models\DiscoveryJob;
use App\Models\DiscoveryTask;
use App\Services\Crawler\BlockedUrlException;
use App\Services\Crawler\ThrottledException;
use App\Support\Deadline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Executes queued discovery tasks within a time budget (PRD §14.2). Each task is claimed with an
 * atomic lease, so overlapping cron runs and manual batches never process the same task twice.
 */
class DiscoveryRunner
{
    public function __construct(
        private readonly AdapterRegistry $adapters,
        private readonly CandidateImporter $importer,
        private readonly DiscoveryOrchestrator $orchestrator,
    ) {}

    /** @return array{tasks: int, candidates: int} */
    public function tick(Deadline $deadline, ?int $jobId = null): array
    {
        $stats = ['tasks' => 0, 'candidates' => 0];
        $minRemaining = (float) config('guild.crawler.timeout') + 2; // never start a request we cannot finish

        while ($deadline->remaining() > $minRemaining) {
            $task = $this->claimNext($jobId);
            if (! $task) {
                break;
            }
            $stats['candidates'] += $this->process($task);
            $stats['tasks']++;
        }

        return $stats;
    }

    public function claimNext(?int $jobId = null): ?DiscoveryTask
    {
        $ids = DB::table('discovery_tasks as t')
            ->join('discovery_jobs as j', 'j.id', '=', 't.discovery_job_id')
            ->where('j.status', DiscoveryJobStatus::Running->value)
            ->where('t.status', DiscoveryTaskStatus::Queued->value)
            ->where('t.available_at', '<=', now())
            ->when($jobId, fn ($q) => $q->where('t.discovery_job_id', $jobId))
            ->orderBy('t.available_at')->orderBy('t.id')
            ->limit(10)
            ->pluck('t.id');

        $lease = (int) config('guild.processing.task_lease_seconds');
        foreach ($ids as $id) {
            $claimed = DB::table('discovery_tasks')
                ->where('id', $id)->where('status', DiscoveryTaskStatus::Queued->value)
                ->update([
                    'status' => DiscoveryTaskStatus::Running->value,
                    'locked_until' => now()->addSeconds($lease),
                    'attempts' => DB::raw('attempts + 1'),
                    'updated_at' => now(),
                ]);
            if ($claimed === 1) {
                return DiscoveryTask::with(['job.leadList.criteria.category', 'dataSource'])->find($id);
            }
        }

        return null;
    }

    /** @return int candidates handled */
    public function process(DiscoveryTask $task): int
    {
        $job = $task->job;
        $list = $job->leadList;
        $source = $task->dataSource;

        if (! $list || ! $list->criteria) {
            $this->finish($task, DiscoveryTaskStatus::Skipped, 'Lead list no longer exists');

            return 0;
        }
        if (! $source || ! $source->isUsable()) {
            $this->finish($task, DiscoveryTaskStatus::Skipped, 'Source is no longer approved and enabled');
            $this->maybeComplete($job);

            return 0;
        }
        if ($this->limitReached($job)) {
            $this->finish($task, DiscoveryTaskStatus::Skipped, 'Discovery limit reached');
            $this->completeForLimit($job);

            return 0;
        }

        try {
            $result = $this->adapters->get($task->adapter)->run($task, $list->criteria, $source);
        } catch (ThrottledException $e) {
            $this->requeue($task, $e->retryAt, countAttempt: false);

            return 0;
        } catch (RobotsDisallowedException|BlockedUrlException $e) {
            $this->finish($task, DiscoveryTaskStatus::Skipped, $e->getMessage());
            $this->maybeComplete($job);

            return 0;
        } catch (Throwable $e) {
            $this->fail($task, $job, $e);

            return 0;
        }

        $counts = ['created' => 0, 'matched' => 0, 'skipped' => 0, 'failed' => 0, 'contacts' => 0];
        foreach ($result->candidates as $candidate) {
            if (empty($candidate['name'])) {
                continue;
            }
            if ($this->limitReached($job)) {
                break;
            }
            $r = $this->importer->import($candidate, $task, $source, $list);
            $counts[$r['outcome']]++;
            $counts['contacts'] += $r['contacts'];
        }

        if ($result->followUps && ! $this->limitReached($job)) {
            $this->orchestrator->queue($job, $source, $task->adapter, $result->followUps);
        }

        DB::transaction(function () use ($task, $job, $counts, $result) {
            $task->update([
                'status' => DiscoveryTaskStatus::Done, 'locked_until' => null, 'finished_at' => now(),
                'results_count' => count($result->candidates), 'last_error' => null,
            ]);
            DiscoveryJob::whereKey($job->id)->update([
                'completed_tasks' => DB::raw('completed_tasks + 1'),
                'companies_found' => DB::raw('companies_found + '.($counts['created'] + $counts['matched'])),
                'companies_created' => DB::raw('companies_created + '.$counts['created']),
                'companies_matched' => DB::raw('companies_matched + '.$counts['matched']),
                'companies_skipped' => DB::raw('companies_skipped + '.$counts['skipped']),
                'contacts_created' => DB::raw('contacts_created + '.$counts['contacts']),
                'last_activity_at' => now(),
            ]);
        });

        $job->refresh();
        $this->limitReached($job) ? $this->completeForLimit($job) : $this->maybeComplete($job);

        return count($result->candidates);
    }

    private function limitReached(DiscoveryJob $job): bool
    {
        $limit = $job->leadList?->discovery_limit;
        if (! $limit) {
            return false;
        }

        return $job->leadList->companies()
            ->wherePivotIn('status', [MembershipStatus::Included->value, MembershipStatus::Finalized->value])
            ->count() >= $limit;
    }

    private function completeForLimit(DiscoveryJob $job): void
    {
        $job->tasks()->where('status', DiscoveryTaskStatus::Queued->value)
            ->update(['status' => DiscoveryTaskStatus::Skipped->value, 'last_error' => 'Discovery limit reached', 'finished_at' => now()]);
        $this->maybeComplete($job);
    }

    private function maybeComplete(DiscoveryJob $job): void
    {
        $pending = $job->tasks()->whereIn('status', [DiscoveryTaskStatus::Queued->value, DiscoveryTaskStatus::Running->value])->exists();
        if (! $pending && $job->isActive()) {
            $job->update(['status' => DiscoveryJobStatus::Completed, 'completed_at' => now()]);
        }
    }

    private function finish(DiscoveryTask $task, DiscoveryTaskStatus $status, ?string $message = null): void
    {
        $task->update(['status' => $status, 'locked_until' => null, 'finished_at' => now(), 'last_error' => $message]);
    }

    private function requeue(DiscoveryTask $task, \DateTimeInterface $at, bool $countAttempt): void
    {
        $task->update([
            'status' => DiscoveryTaskStatus::Queued,
            'available_at' => $at,
            'locked_until' => null,
            'attempts' => $countAttempt ? $task->attempts : max(0, $task->attempts - 1),
        ]);
    }

    private function fail(DiscoveryTask $task, DiscoveryJob $job, Throwable $e): void
    {
        $message = Str::limit($e->getMessage(), 500);
        if ($task->attempts < (int) config('guild.processing.max_task_attempts')) {
            // Exponential backoff: 2, 4, 8 … minutes.
            $task->update(['last_error' => $message]);
            $this->requeue($task, now()->addMinutes(2 ** $task->attempts), countAttempt: true);

            return;
        }

        $this->finish($task, DiscoveryTaskStatus::Failed, $message);
        DiscoveryJob::whereKey($job->id)->update([
            'failed_tasks' => DB::raw('failed_tasks + 1'),
            'last_error' => $message,
            'last_activity_at' => now(),
        ]);
        $this->maybeComplete($job->refresh());
    }

    /** Return tasks whose lease expired (worker killed mid-task) to the queue. */
    public function recoverExpiredLeases(): int
    {
        $max = (int) config('guild.processing.max_task_attempts');
        $expired = fn () => DB::table('discovery_tasks')
            ->where('status', DiscoveryTaskStatus::Running->value)
            ->where('locked_until', '<', now());

        // Tasks that keep dying mid-run (e.g. killed by the host) eventually fail instead of looping.
        $failedJobIds = (clone $expired())->where('attempts', '>=', $max)->pluck('discovery_job_id')->unique();
        $failed = $expired()->where('attempts', '>=', $max)->update([
            'status' => DiscoveryTaskStatus::Failed->value, 'locked_until' => null, 'finished_at' => now(),
            'last_error' => 'Worker stopped before the task finished (lease expired) too many times', 'updated_at' => now(),
        ]);
        foreach ($failedJobIds as $jobId) {
            if ($job = DiscoveryJob::find($jobId)) {
                $job->update(['failed_tasks' => $job->tasks()->where('status', DiscoveryTaskStatus::Failed->value)->count()]);
                $this->maybeComplete($job->refresh());
            }
        }

        $requeued = $expired()->update(['status' => DiscoveryTaskStatus::Queued->value, 'locked_until' => null, 'updated_at' => now()]);

        return $failed + $requeued;
    }
}
