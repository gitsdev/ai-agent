<?php

namespace App\Services\Discovery;

use App\Enums\EmailRequirement;
use App\Enums\WebsiteRequirement;
use App\Models\LeadListCriteria;
use App\Services\Leads\Normalizer;

/** Applies the lead list's website / email / status requirements to a discovered candidate. */
class CriteriaFilter
{
    public function __construct(private readonly Normalizer $normalizer) {}

    /** Null when the candidate qualifies, otherwise the reason it was skipped. */
    public function rejectReason(array $c, LeadListCriteria $criteria): ?string
    {
        $hasWebsite = $this->normalizer->domain($c['website'] ?? null) !== null;
        $hasEmail = $this->normalizer->email($c['email'] ?? null) !== null
            || collect($c['contacts'] ?? [])->contains(fn ($p) => ! empty($p['email']));

        return match (true) {
            $criteria->website_requirement === WebsiteRequirement::With && ! $hasWebsite => 'No website (list requires one)',
            $criteria->website_requirement === WebsiteRequirement::Without && $hasWebsite => 'Has a website (list requires none)',
            $criteria->email_requirement === EmailRequirement::RequirePublished && ! $hasEmail => 'No published email (list requires one)',
            $criteria->business_status_requirement === 'active' && in_array($c['business_status'] ?? null, ['dissolved', 'closed', 'inactive'], true) => 'Business is not active',
            default => null,
        };
    }
}
