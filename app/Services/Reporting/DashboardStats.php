<?php

namespace App\Services\Reporting;

use App\Enums\ContactRole;
use App\Enums\DiscoveryJobStatus;
use App\Enums\EmailClassification;
use App\Enums\LeadListStatus;
use App\Enums\ReviewStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CompanyDuplicateCandidate;
use App\Models\ContactEmail;
use App\Models\DiscoveryJob;
use App\Models\LeadList;
use App\Models\WebsiteEnrichment;
use App\Models\AiTask;
use App\Models\LeadScore;
use App\Services\AI\AIBudgetService;

/** Dashboard KPIs (PRD §12). Metrics for later modules are added as they are delivered. */
class DashboardStats
{
    /** @return array<string, int|string|null> label => value (null = module not delivered yet) */
    public function tiles(): array
    {
        $emails = ContactEmail::query()->selectRaw('classification, COUNT(*) n')->groupBy('classification')->pluck('n', 'classification');

        return [
            'Businesses discovered' => Company::count(),
            'Decision-makers identified' => Contact::where('contact_role', '!=', ContactRole::Other->value)->count(),
            'Published emails' => (int) ($emails[EmailClassification::Published->value] ?? 0),
            'Owners identified' => Company::where('owner_identified', true)->count(),
            'Websites analysed' => Company::whereNotNull('last_enriched_at')->count(),
            'Website analyses queued' => WebsiteEnrichment::whereIn('status', ['queued', 'running'])->count(),
            'Inferred emails' => (int) ($emails[EmailClassification::Inferred->value] ?? 0),
            'Leads awaiting review' => Company::where('review_status', ReviewStatus::Pending->value)->count(),
            'Active lead lists' => LeadList::where('status', LeadListStatus::Active->value)->count(),
            'Qualified leads' => LeadScore::where('is_current', true)->whereIn('suitability', ['high', 'medium'])->count(),
            'AI tasks queued' => AiTask::whereIn('status', ['queued', 'running'])->count(),
            'Active campaigns' => null,  // Phase 6
            'Emails delivered' => null,  // Phase 6
            'Replies received' => null,  // Phase 6
            'Claude budget today' => $this->claudeBudget(),
            'Pending discovery jobs' => DiscoveryJob::whereIn('status', [DiscoveryJobStatus::Running->value, DiscoveryJobStatus::Paused->value])->count(),
            'Discovery jobs with failures' => DiscoveryJob::where('failed_tasks', '>', 0)->where('created_at', '>=', now()->subDays(7))->count(),
            'Possible duplicates' => CompanyDuplicateCandidate::where('status', 'open')->count(),
        ];
    }

    private function claudeBudget(): string
    {
        $s = app(AIBudgetService::class)->status();

        return '$'.number_format($s['spent'] + $s['reserved'], 3).' / $'.number_format($s['limit'], 2);
    }
}
