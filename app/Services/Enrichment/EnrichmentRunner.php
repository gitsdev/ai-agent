<?php

namespace App\Services\Enrichment;

use App\Enums\EnrichmentStatus;
use App\Models\Company;
use App\Models\WebsiteEnrichment;
use App\Services\Audit\ActivityLogger;
use App\Services\Crawler\ThrottledException;
use App\Support\Deadline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Queues and runs website analyses (PRD §14.2 pattern: bounded ticks, atomic leases, backoff).
 * Steps of different companies interleave, so one site's crawl delay never blocks the others.
 */
class EnrichmentRunner
{
    public function __construct(
        private readonly WebsiteEnricher $enricher,
        private readonly ActivityLogger $audit,
    ) {}

    /**
     * Queue an analysis unless one is already pending, or (without $force) the site was analysed recently.
     */
    public function queue(Company $company, ?int $userId = null, bool $force = false): ?WebsiteEnrichment
    {
        if (blank($company->website) && blank($company->primary_domain)) {
            return null;
        }
        $pending = $company->enrichments()->whereIn('status', [EnrichmentStatus::Queued->value, EnrichmentStatus::Running->value])->first();
        if ($pending) {
            return $pending;
        }
        $days = (int) config('guild.enrichment.refresh_days');
        if (! $force && $company->last_enriched_at && $company->last_enriched_at->gt(now()->subDays($days))) {
            return null;
        }

        return WebsiteEnrichment::create([
            'company_id' => $company->id,
            'status' => EnrichmentStatus::Queued,
            'available_at' => now(),
            'requested_by' => $userId,
        ]);
    }

    /** @return array{steps: int, finished: int} */
    public function tick(Deadline $deadline, ?int $companyId = null): array
    {
        $stats = ['steps' => 0, 'finished' => 0];
        $minRemaining = (float) config('guild.crawler.timeout') + 2;

        while ($deadline->remaining() > $minRemaining) {
            $run = $this->claimNext($companyId);
            if (! $run) {
                break;
            }
            $stats['steps']++;
            $stats['finished'] += $this->process($run) ? 1 : 0;
        }

        return $stats;
    }

    public function claimNext(?int $companyId = null): ?WebsiteEnrichment
    {
        $ids = WebsiteEnrichment::query()
            ->where('status', EnrichmentStatus::Queued->value)
            ->where('available_at', '<=', now())
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->orderByRaw('requested_by IS NULL')      // runs a person asked for go first
            ->orderBy('available_at')->orderBy('id')
            ->limit(10)->pluck('id');

        $lease = (int) config('guild.processing.task_lease_seconds');
        foreach ($ids as $id) {
            $claimed = DB::table('website_enrichments')
                ->where('id', $id)->where('status', EnrichmentStatus::Queued->value)
                ->update([
                    'status' => EnrichmentStatus::Running->value,
                    'locked_until' => now()->addSeconds($lease),
                    'attempts' => DB::raw('attempts + 1'),
                    'started_at' => DB::raw("COALESCE(started_at, '".now()->toDateTimeString()."')"),
                    'updated_at' => now(),
                ]);
            if ($claimed === 1) {
                return WebsiteEnrichment::with('company')->find($id);
            }
        }

        return null;
    }

    /** One step. Returns true when the run finished (done, skipped or failed). */
    public function process(WebsiteEnrichment $run): bool
    {
        if (! $run->company) {
            $run->delete();

            return true;
        }

        try {
            $finished = $this->enricher->step($run);
        } catch (ThrottledException $e) {
            $this->requeue($run, $e->retryAt, $run->attempts - 1);

            return false;
        } catch (SkipEnrichmentException $e) {
            $run->update(['status' => EnrichmentStatus::Skipped, 'last_error' => $e->getMessage(), 'locked_until' => null, 'finished_at' => now()]);
            $run->company->forceFill(['last_enriched_at' => now()])->saveQuietly();   // don't retry daily
            app(\App\Services\AI\AiWorkflow::class)->afterEnrichment($run->company);

            return true;
        } catch (Throwable $e) {
            $message = Str::limit($e->getMessage(), 490);
            if ($run->attempts < (int) config('guild.processing.max_task_attempts')) {
                $run->last_error = $message;
                $this->requeue($run, now()->addMinutes(2 ** $run->attempts), $run->attempts);

                return false;
            }
            $run->update(['status' => EnrichmentStatus::Failed, 'last_error' => $message, 'locked_until' => null, 'finished_at' => now()]);

            return true;
        }

        if ($finished) {
            $run->update(['status' => EnrichmentStatus::Done, 'locked_until' => null, 'finished_at' => now(), 'last_error' => null]);
            $this->audit->log('company.website_analysed', $run->company, $run->summary ?? [], $run->requested_by);
            app(\App\Services\AI\AiWorkflow::class)->afterEnrichment($run->company);

            return true;
        }

        // Next page of the same site after its crawl delay; a successful step resets the retry count.
        $delay = (int) $this->enricher->source()->crawl_delay_seconds;
        $this->requeue($run, now()->addSeconds($delay), 0);

        return false;
    }

    private function requeue(WebsiteEnrichment $run, \DateTimeInterface $at, int $attempts): void
    {
        $run->forceFill([
            'status' => EnrichmentStatus::Queued, 'available_at' => $at, 'locked_until' => null, 'attempts' => max(0, $attempts),
        ])->save();
    }

    public function recoverExpiredLeases(): int
    {
        $max = (int) config('guild.processing.max_task_attempts');
        $base = fn () => DB::table('website_enrichments')->where('status', EnrichmentStatus::Running->value)->where('locked_until', '<', now());

        $failed = $base()->where('attempts', '>=', $max)->update([
            'status' => EnrichmentStatus::Failed->value, 'locked_until' => null, 'finished_at' => now(), 'updated_at' => now(),
            'last_error' => 'Worker stopped before the step finished (lease expired) too many times',
        ]);
        $requeued = $base()->update(['status' => EnrichmentStatus::Queued->value, 'locked_until' => null, 'updated_at' => now()]);

        return $failed + $requeued;
    }
}
