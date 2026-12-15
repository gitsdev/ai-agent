<?php

namespace App\Livewire\LeadLists;

use App\Enums\DiscoveryJobStatus;
use App\Models\DiscoveryJob;
use App\Models\LeadList;
use App\Services\Discovery\DiscoveryOrchestrator;
use App\Services\Discovery\DiscoveryRunner;
use App\Support\Deadline;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Discovery controls on a lead list (PRD §4.4, §14.2). Cron advances jobs every 15 minutes; a user can
 * also run a short batch now, or keep batches running while the page stays open.
 */
class DiscoveryPanel extends Component
{
    public LeadList $leadList;

    public bool $autoRun = false;

    public ?string $lastBatch = null;

    public ?string $notice = null;

    public function mount(LeadList $leadList): void
    {
        $this->leadList = $leadList;
    }

    private function job(): ?DiscoveryJob
    {
        return $this->leadList->discoveryJobs()->latest('id')->first();
    }

    public function start(DiscoveryOrchestrator $orchestrator): void
    {
        $this->authorize('update', $this->leadList);
        abort_unless(Auth::user()->can('discovery.run'), 403);
        $job = $orchestrator->start($this->leadList, Auth::id());
        $this->dispatch('discovery-updated')->to(Show::class);
        $this->notice = $job->total_tasks
            ? "Discovery started with {$job->total_tasks} task(s)."
            : 'Nothing to discover: '.($job->last_error ?? 'no tasks.');
    }

    public function runBatch(DiscoveryRunner $runner): void
    {
        abort_unless(Auth::user()->can('discovery.run'), 403);
        $job = $this->job();
        if (! $job || $job->status !== DiscoveryJobStatus::Running) {
            $this->autoRun = false;

            return;
        }

        // One batch at a time per job, so a double click or two open tabs don't pile up work.
        $lock = Cache::lock("guild:discovery-batch:{$job->id}", (int) config('guild.processing.lock_ttl_seconds'));
        if (! $lock->get()) {
            $this->lastBatch = 'A batch is already running for this job.';

            return;
        }
        try {
            $stats = $runner->tick(Deadline::seconds((float) config('guild.processing.manual_tick_seconds')), $job->id);
        } finally {
            $lock->release();
        }

        $this->lastBatch = sprintf('Last batch: %d task(s), %d candidate(s) at %s.', $stats['tasks'], $stats['candidates'], now()->format('H:i:s'));
        if (! $job->refresh()->isActive()) {
            $this->autoRun = false;
        }
        $this->dispatch('discovery-updated')->to(Show::class);
    }

    public function control(string $action, DiscoveryOrchestrator $orchestrator): void
    {
        $this->authorize('update', $this->leadList);
        abort_unless(Auth::user()->can('discovery.run'), 403);
        $job = $this->job();
        if (! $job) {
            return;
        }
        match ($action) {
            'pause' => $orchestrator->pause($job),
            'resume' => $orchestrator->resume($job),
            'cancel' => $orchestrator->cancel($job),
            default => null,
        };
        if ($action !== 'resume') {
            $this->autoRun = false;
        }
    }

    #[On('list-status-changed')]
    public function refreshList(): void
    {
        $this->leadList->refresh();
    }

    public function render()
    {
        $job = $this->job();

        return view('livewire.lead-lists.discovery-panel', [
            'job' => $job,
            'pending' => $job?->pendingTasksCount() ?? 0,
            'nextTaskAt' => $job?->tasks()->where('status', 'queued')->min('available_at'),
            'results' => $job?->results()->with('company:id,name')->latest('id')->limit(15)->get() ?? collect(),
            'sources' => $job ? $job->tasks()->join('data_sources', 'data_sources.id', '=', 'discovery_tasks.data_source_id')
                ->selectRaw('data_sources.name, data_sources.adapter, discovery_tasks.status, COUNT(*) as n')
                ->groupBy('data_sources.name', 'data_sources.adapter', 'discovery_tasks.status')->get()->groupBy('name') : collect(),
            'canRun' => Auth::user()->can('discovery.run'),
        ]);
    }
}
