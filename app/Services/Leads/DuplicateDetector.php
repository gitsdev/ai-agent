<?php

namespace App\Services\Leads;

use App\Models\Company;
use App\Models\CompanyDuplicateCandidate;

/**
 * Fuzzy duplicate detection (PLAN §4.2 step 4): similar names in the same city are not merged
 * automatically; they are queued for a person to merge or dismiss.
 */
class DuplicateDetector
{
    public const THRESHOLD = 88;

    public function check(Company $company): ?CompanyDuplicateCandidate
    {
        $first = strtok($company->normalized_name, ' ');
        if (! $first || strlen($first) < 3) {
            return null;
        }

        $candidates = Company::query()
            ->whereKeyNot($company->id)
            ->where('country_code', $company->country_code)
            ->when($company->city, fn ($q) => $q->where('city', $company->city))
            ->where('normalized_name', 'like', substr($first, 0, 3).'%')
            ->limit(50)
            ->get(['id', 'normalized_name', 'primary_domain']);

        $best = null;
        $bestScore = 0.0;
        foreach ($candidates as $other) {
            // Different known domains = different businesses.
            if ($company->primary_domain && $other->primary_domain && $company->primary_domain !== $other->primary_domain) {
                continue;
            }
            similar_text($company->normalized_name, $other->normalized_name, $pct);
            if ($pct > $bestScore) {
                [$best, $bestScore] = [$other, $pct];
            }
        }

        if (! $best || $bestScore < self::THRESHOLD) {
            return null;
        }

        return CompanyDuplicateCandidate::firstOrCreate(
            ['company_id' => $company->id, 'duplicate_of_id' => $best->id],
            ['similarity' => (int) round($bestScore)],
        );
    }
}
