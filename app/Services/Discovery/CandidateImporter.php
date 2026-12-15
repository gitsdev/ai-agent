<?php

namespace App\Services\Discovery;

use App\Enums\EmailClassification;
use App\Enums\ExtractionMethod;
use App\Models\Company;
use App\Models\DataSource;
use App\Models\DiscoveryResult;
use App\Models\DiscoveryTask;
use App\Models\LeadList;
use App\Services\Enrichment\EnrichmentRunner;
use App\Services\Leads\CompanyResolver;
use App\Services\Leads\ContactRanker;
use App\Services\Leads\ContactResolver;
use App\Services\Leads\EmailService;
use App\Services\Leads\LeadListService;
use App\Services\Leads\ProvenanceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Saves one discovered candidate: central company, contacts, published emails, list membership, result log. */
class CandidateImporter
{
    public function __construct(
        private readonly CompanyResolver $companies,
        private readonly ContactResolver $contacts,
        private readonly EmailService $emails,
        private readonly LeadListService $lists,
        private readonly CriteriaFilter $filter,
    ) {}

    /** @return array{outcome: string, contacts: int} */
    public function import(array $c, DiscoveryTask $task, DataSource $source, LeadList $list): array
    {
        $result = fn (string $outcome, ?Company $company = null, ?string $message = null, int $contacts = 0) => tap(
            ['outcome' => $outcome, 'contacts' => $contacts],
            fn () => DiscoveryResult::create([
                'discovery_job_id' => $task->discovery_job_id,
                'discovery_task_id' => $task->id,
                'company_id' => $company?->id,
                'outcome' => $outcome,
                'name' => Str::limit((string) ($c['name'] ?? ''), 250, ''),
                'source_url' => Str::limit((string) ($c['source_url'] ?? $task->url), 990, ''),
                'message' => $message ? Str::limit($message, 250, '') : null,
                'raw' => array_filter(['raw' => $c['raw'] ?? null, 'website' => $c['website'] ?? null]) ?: null,
            ]),
        );

        if ($reason = $this->filter->rejectReason($c, $list->criteria)) {
            return $result('skipped', null, $reason);
        }

        try {
            return DB::transaction(function () use ($c, $task, $source, $list, $result) {
                $ctx = new ProvenanceContext(
                    method: ExtractionMethod::tryFrom((string) ($c['method'] ?? '')) ?? ExtractionMethod::HtmlRule,
                    dataSourceId: $source->id,
                    sourceUrl: Str::limit((string) ($c['source_url'] ?? $task->url), 490, ''),
                    confidence: isset($c['confidence']) ? (int) $c['confidence'] : null,
                    userId: null,
                );

                $criteria = $list->criteria;
                [$company, $created] = $this->companies->resolve($c + [
                    'industry_id' => $criteria->industry_id,
                    'business_category_id' => $criteria->business_category_id,
                ], $ctx);

                $extra = [];
                if (! empty($c['business_status']) && $company->business_status === 'unknown') {
                    $extra['business_status'] = $c['business_status'];
                }
                if (! empty($c['social_links']) && empty($company->social_links)) {
                    $extra['social_links'] = array_values(array_unique($c['social_links']));
                }
                if ($extra) {
                    $company->update($extra);
                }

                if (! empty($c['email'])) {
                    $this->emails->attach($company, null, $c['email'], EmailClassification::Published, $ctx);
                }

                $newContacts = 0;
                foreach ((array) ($c['contacts'] ?? []) as $person) {
                    if (empty($person['full_name'])) {
                        continue;
                    }
                    try {
                        [$contact, $isNew] = $this->contacts->resolve($company, $person, $ctx);
                        $newContacts += $isNew ? 1 : 0;
                        if (! empty($person['email'])) {
                            $this->emails->attach($company, $contact, $person['email'], EmailClassification::Published, $ctx);
                        }
                    } catch (\InvalidArgumentException) {
                        // unusable name: ignore this person, keep the company
                    }
                }

                $this->lists->addCompanies($list, [$company->id], null, 'discovery');
                app(ContactRanker::class)->refresh($company);
                if (config('guild.enrichment.auto_after_discovery')) {
                    app(EnrichmentRunner::class)->queue($company);
                }
                app(\App\Services\AI\AiWorkflow::class)->afterCreated($company);   // no website: score from what we have

                return $result($created ? 'created' : 'matched', $company, null, $newContacts);
            });
        } catch (Throwable $e) {
            return $result('failed', null, $e->getMessage());
        }
    }
}
