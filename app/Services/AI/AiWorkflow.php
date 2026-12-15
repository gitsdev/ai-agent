<?php

namespace App\Services\AI;

use App\Enums\AiTaskStatus;
use App\Enums\AiTaskType;
use App\Enums\ContactRole;
use App\Enums\EnrichmentStatus;
use App\Enums\ExtractionMethod;
use App\Enums\AiProvider;
use App\Models\AiTask;
use App\Models\AiTaskSetting;
use App\Models\Company;
use App\Models\CompanyInsight;
use App\Models\Contact;
use App\Models\LeadScore;
use App\Services\AI\Prompts\ContactRolePrompt;
use App\Services\AI\Prompts\LeadQualificationPrompt;
use App\Services\AI\Prompts\WebsiteSummaryPrompt;
use App\Services\Audit\ActivityLogger;
use App\Services\Leads\ContactRanker;
use App\Services\Provenance\ProvenanceRecorder;
use App\Support\Deadline;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Queues and runs AI tasks per company (PRD §9, PLAN §6): website analysis → lead scoring →
 * (for high scores) detailed qualification; contact-role classification for titles the rules could not map.
 * Same tick/lease/backoff pattern as discovery and enrichment, so it fits shared hosting.
 */
class AiWorkflow
{
    public function __construct(
        private readonly AIProviderRouter $router,
        private readonly LeadScoringService $scoring,
        private readonly AIBudgetService $budget,
        private readonly ProvenanceRecorder $provenance,
        private readonly ContactRanker $ranker,
        private readonly ActivityLogger $audit,
    ) {}

    public function autoEnabled(): bool
    {
        return (bool) Settings::get('qualification.auto') && $this->router->anyAvailable();
    }

    /** At least one provider has a key and is enabled (manual qualification is possible). */
    public function providersAvailable(): bool
    {
        return $this->router->anyAvailable();
    }

    /** Queue a task unless the same one is already pending for this company. */
    public function queue(Company $company, AiTaskType $type, array $context = [], ?int $userId = null): AiTask
    {
        $pending = AiTask::where('company_id', $company->id)->where('task_type', $type->value)
            ->whereIn('status', [AiTaskStatus::Queued->value, AiTaskStatus::Running->value, AiTaskStatus::AwaitingBudget->value])
            ->first();
        if ($pending) {
            if ($context && $pending->status !== AiTaskStatus::Running) {
                $pending->update(['context' => array_merge($pending->context ?? [], $context), 'requested_by' => $pending->requested_by ?? $userId]);
            }

            return $pending;
        }

        return AiTask::create([
            'company_id' => $company->id,
            'task_type' => $type,
            'status' => AiTaskStatus::Queued,
            'context' => $context ?: null,
            'available_at' => now(),
            'requested_by' => $userId,
        ]);
    }

    /** Start qualification for a company: website analysis first when pages were read, otherwise scoring. */
    public function qualify(Company $company, ?int $userId = null): AiTask
    {
        $hasPages = ! empty($this->pages($company));

        return $this->queue($company, $hasPages ? AiTaskType::WebsiteSummary : AiTaskType::LeadScoring, [], $userId);
    }

    /** Hook: a website analysis finished (done or skipped). */
    public function afterEnrichment(Company $company): void
    {
        if ($this->autoEnabled()) {
            $this->qualify($company);
            if ($company->contacts()->where('contact_role', ContactRole::Other->value)->whereNotNull('job_title')->exists()) {
                $this->queue($company, AiTaskType::ContactRoleClassification);
            }
        }
    }

    /** Hook: a company without a website was discovered or imported. */
    public function afterCreated(Company $company): void
    {
        if (blank($company->website) && blank($company->primary_domain) && $this->autoEnabled()) {
            $this->queue($company, AiTaskType::LeadScoring);
        }
    }

    // ---------------------------------------------------------------- running

    /** @return array{run: int, done: int} */
    public function tick(Deadline $deadline, ?int $companyId = null): array
    {
        $stats = ['run' => 0, 'done' => 0];
        // A provider call can take its full timeout; leave room so the PHP limit is never hit mid-call.
        $minRemaining = max((int) config('guild.ai.claude.timeout_seconds'), (int) config('guild.ai.gemini.timeout_seconds')) + 3;

        while ($deadline->remaining() > $minRemaining) {
            $task = $this->claimNext($companyId);
            if (! $task) {
                break;
            }
            $stats['run']++;
            $stats['done'] += $this->process($task) === AiTaskStatus::Done ? 1 : 0;
        }

        return $stats;
    }

    public function claimNext(?int $companyId = null, ?int $taskId = null): ?AiTask
    {
        $ids = AiTask::query()
            ->whereIn('status', [AiTaskStatus::Queued->value, AiTaskStatus::AwaitingBudget->value])
            ->where('available_at', '<=', now())
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->when($taskId, fn ($q) => $q->whereKey($taskId))
            ->orderByRaw('requested_by IS NULL')
            ->orderBy('available_at')->orderBy('id')
            ->limit(10)->get(['id', 'status']);

        $lease = max((int) config('guild.processing.task_lease_seconds'), (int) config('guild.ai.claude.timeout_seconds') * 2 + 30);
        foreach ($ids as $row) {
            $claimed = DB::table('ai_tasks')
                ->where('id', $row->id)->where('status', $row->status->value)
                ->update([
                    'status' => AiTaskStatus::Running->value,
                    'locked_until' => now()->addSeconds($lease),
                    'attempts' => DB::raw('attempts + 1'),
                    'updated_at' => now(),
                ]);
            if ($claimed === 1) {
                return AiTask::with('company')->find($row->id);
            }
        }

        return null;
    }

    public function process(AiTask $task): AiTaskStatus
    {
        if (! $task->company) {
            $task->delete();

            return AiTaskStatus::Failed;
        }

        try {
            $result = match ($task->task_type) {
                AiTaskType::WebsiteSummary => $this->websiteSummary($task),
                AiTaskType::LeadScoring, AiTaskType::ComplexQualification => $this->leadScoring($task),
                AiTaskType::ContactRoleClassification => $this->contactRoles($task),
            };
        } catch (AwaitingBudgetException $e) {
            return $this->finish($task, AiTaskStatus::AwaitingBudget, $e->getMessage(), availableAt: $this->budget->nextReset(), attempts: 0);
        } catch (AiUnavailableException $e) {
            return $this->finish($task, AiTaskStatus::NeedsReview, $e->getMessage());
        } catch (Throwable $e) {
            $retryable = ! $e instanceof AiProviderException || $e->retryable;
            if ($retryable && $task->attempts < (int) config('guild.processing.max_task_attempts')) {
                return $this->finish($task, AiTaskStatus::Queued, $e->getMessage(), availableAt: now()->addMinutes(2 ** $task->attempts), attempts: $task->attempts);
            }

            return $this->finish($task, AiTaskStatus::Failed, $e->getMessage());
        }

        $task->forceFill(['provider' => $result?->provider->value])->save();
        $this->finish($task, AiTaskStatus::Done);

        return AiTaskStatus::Done;
    }

    /**
     * Run at most one due task for a company (manual "Qualify" button / page polling). One provider call per
     * web request keeps it well inside the 60-second PHP limit on shared hosting.
     */
    public function runOne(Company $company): ?AiTaskStatus
    {
        $task = $this->claimNext($company->id);

        return $task ? $this->process($task) : null;
    }

    /** @return \Illuminate\Support\Collection<int, AiTask> */
    public function pendingFor(Company $company)
    {
        return AiTask::where('company_id', $company->id)
            ->whereIn('status', [AiTaskStatus::Queued->value, AiTaskStatus::Running->value, AiTaskStatus::AwaitingBudget->value])
            ->orderBy('id')->get();
    }

    private function finish(AiTask $task, AiTaskStatus $status, ?string $error = null, ?Carbon $availableAt = null, ?int $attempts = null): AiTaskStatus
    {
        $data = [
            'status' => $status,
            'locked_until' => null,
            'last_error' => $error ? Str::limit($error, 490) : null,
            'finished_at' => in_array($status, [AiTaskStatus::Done, AiTaskStatus::Failed, AiTaskStatus::NeedsReview], true) ? now() : null,
        ];
        if ($availableAt) {
            $data['available_at'] = $availableAt;
        }
        if ($attempts !== null) {
            $data['attempts'] = $attempts;
        }
        $task->forceFill($data)->save();

        return $status;
    }

    public function recoverExpiredLeases(): int
    {
        $max = (int) config('guild.processing.max_task_attempts');
        $base = fn () => DB::table('ai_tasks')->where('status', AiTaskStatus::Running->value)->where('locked_until', '<', now());

        $failed = $base()->where('attempts', '>=', $max)->update([
            'status' => AiTaskStatus::Failed->value, 'locked_until' => null, 'finished_at' => now(), 'updated_at' => now(),
            'last_error' => 'Worker stopped before the AI call finished (lease expired) too many times',
        ]);
        $requeued = $base()->update(['status' => AiTaskStatus::Queued->value, 'locked_until' => null, 'updated_at' => now()]);

        return $failed + $requeued;
    }

    /** Daily rollover: tasks waiting for the Claude budget become available again. */
    public function releaseAwaitingBudget(): int
    {
        return AiTask::where('status', AiTaskStatus::AwaitingBudget->value)->update(['available_at' => now(), 'updated_at' => now()]);
    }

    // ---------------------------------------------------------------- handlers

    private function websiteSummary(AiTask $task): ?AiResult
    {
        $company = $task->company;
        $pages = $this->pages($company);
        if (! $pages) {
            // Nothing to analyse: go straight to scoring.
            $this->queue($company, AiTaskType::LeadScoring, [], $task->requested_by);

            return null;
        }

        $request = (new WebsiteSummaryPrompt)->request($this->input($company) + ['pages' => $pages]);
        $result = $this->router->run($request, $company, $task->context ?? []);
        $d = $result->data;

        CompanyInsight::create([
            'company_id' => $company->id,
            'task_type' => AiTaskType::WebsiteSummary->value,
            'payload' => $d,
            'provider' => $result->provider->value,
            'model' => $result->model,
            'prompt_version' => $result->promptVersion,
            'ai_usage_log_id' => $result->log->id,
        ]);

        // Fill only blank fields; AI values are recorded as AI inferences (PRD §11).
        $fill = [];
        if (blank($company->description) && filled($d['summary'] ?? null)) {
            $fill['description'] = Str::limit((string) $d['summary'], 1000);
        }
        if (empty($company->services) && ! empty($d['services'])) {
            $fill['services'] = array_slice(array_values($d['services']), 0, 15);
        }
        if (blank($company->size_estimate) && in_array($d['size_estimate'] ?? '', ['micro', 'small', 'medium', 'large'], true)) {
            $fill['size_estimate'] = $d['size_estimate'];
        }
        if (! $company->locations_count && (int) ($d['locations_count'] ?? 0) > 0) {
            $fill['locations_count'] = (int) $d['locations_count'];
        }
        if ($fill) {
            $company->forceFill($fill)->saveQuietly();
            $method = $result->provider === AiProvider::Claude ? ExtractionMethod::AiClaude : ExtractionMethod::AiGemini;
            $this->provenance->recordMany($company, $fill, $method, $company->website, null, 60);
        }

        $this->queue($company, AiTaskType::LeadScoring, [], $task->requested_by);

        return $result;
    }

    private function leadScoring(AiTask $task): AiResult
    {
        $company = $task->company;
        $pages = $this->pages($company);
        $insight = CompanyInsight::where('company_id', $company->id)->where('task_type', AiTaskType::WebsiteSummary->value)->latest('id')->first();
        $type = $task->task_type;

        $request = (new LeadQualificationPrompt($type))->request($this->input($company) + [
            'pages' => $pages,
            'summary' => $insight ? array_intersect_key($insight->payload, array_flip(['summary', 'business_model', 'services', 'software_needs', 'opportunities'])) : null,
        ]);

        $context = $task->context ?? [];
        if ($type === AiTaskType::ComplexQualification) {
            $context['score'] ??= $company->opportunity_score;
        }
        $result = $this->router->run($request, $company, $context);
        $score = $this->scoring->store($company, $result, $type, array_keys($pages));

        $this->audit->log('company.qualified', $company, [
            'score' => $score->total, 'task' => $type->value, 'provider' => $result->provider->value, 'fallback' => $result->fallbackReason,
        ], $task->requested_by);

        // PRD §9.2: high-potential leads get a detailed qualification (Claude, budget permitting).
        if ($type === AiTaskType::LeadScoring) {
            $setting = AiTaskSetting::for(AiTaskType::ComplexQualification);
            if ($setting->allow_claude && $setting->escalate_at_score !== null && $score->total >= $setting->escalate_at_score) {
                $this->queue($company, AiTaskType::ComplexQualification, ['score' => $score->total], $task->requested_by);
            }
        }

        return $result;
    }

    private function contactRoles(AiTask $task): ?AiResult
    {
        $company = $task->company;
        $contacts = Contact::where('company_id', $company->id)->where('contact_role', ContactRole::Other->value)
            ->whereNotNull('job_title')->where('job_title', '!=', '')->limit(30)->get();
        if ($contacts->isEmpty()) {
            return null;
        }
        $titles = $contacts->pluck('job_title')->map(fn ($t) => trim($t))->unique()->values()->all();

        $request = (new ContactRolePrompt)->request(['category' => $this->input($company)['category'], 'titles' => $titles]);
        $result = $this->router->run($request, $company, $task->context ?? []);

        $map = [];
        foreach ((array) ($result->data['roles'] ?? []) as $row) {
            $role = ContactRole::tryFrom((string) ($row['role'] ?? ''));
            if ($role && isset($row['title'])) {
                $map[mb_strtolower(trim($row['title']))] = $role;
            }
        }
        $method = $result->provider === AiProvider::Claude ? ExtractionMethod::AiClaude : ExtractionMethod::AiGemini;
        foreach ($contacts as $contact) {
            $role = $map[mb_strtolower(trim($contact->job_title))] ?? null;
            if ($role && $role !== ContactRole::Other) {
                $contact->update(['contact_role' => $role]);
                $this->provenance->record($contact, 'contact_role', $role->value, $method, null, null, 60);
            }
        }
        $this->ranker->refresh($company);

        return $result;
    }

    // ---------------------------------------------------------------- inputs

    /** Page texts read by the latest completed website analysis, keyed by URL. @return array<string, string> */
    public function pages(Company $company): array
    {
        $run = $company->enrichments()->where('status', EnrichmentStatus::Done->value)->latest('id')->first();

        return array_filter((array) ($run?->findings['pages'] ?? []), fn ($t) => is_string($t) && trim($t) !== '');
    }

    private function input(Company $company): array
    {
        $company->loadMissing(['industry', 'category', 'country']);
        $roles = Contact::where('company_id', $company->id)->where('contact_role', '!=', ContactRole::Other->value)
            ->pluck('contact_role')->map(fn ($r) => $r->value)->unique()->implode(', ');

        return [
            'name' => $company->name,
            'location' => collect([$company->city, $company->region, $company->country?->name ?? $company->country_code])->filter()->implode(', ') ?: 'unknown',
            'category' => collect([$company->industry?->name, $company->category?->name])->filter()->implode(' / ') ?: 'unknown',
            'website' => $company->website ?: 'none',
            'description' => $company->description ?: 'none',
            'tech' => $this->tech($company),
            'roles' => $roles ?: 'none',
        ];
    }

    private function tech(Company $company): string
    {
        $t = $company->tech_indicators ?? [];
        if (! $t) {
            return $company->website ? 'unknown' : 'no website';
        }
        $flat = [];
        foreach ($t as $k => $v) {
            $flat[] = is_array($v) ? $k.': '.implode(', ', array_map(fn ($x) => is_scalar($x) ? (string) $x : json_encode($x), $v)) : (is_int($k) ? (string) $v : $k.': '.json_encode($v));
        }

        return Str::limit(implode('; ', $flat), 600);
    }

    public function currentScore(Company $company): ?LeadScore
    {
        return LeadScore::where('company_id', $company->id)->where('is_current', true)->latest('id')->first();
    }
}
