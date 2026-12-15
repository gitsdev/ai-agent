<?php

namespace App\Services\AI;

use App\Enums\AiTaskType;
use App\Enums\ContactRole;
use App\Enums\EmailClassification;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DataProvenance;
use App\Models\LeadScore;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Lead score 0–100 (PRD §8.1). The AI supplies sub-scores for relevance, software requirements, growth and
 * digital opportunity; decision-maker availability and data reliability are computed here from the database.
 * Weights are applied in PHP, so changing them re-scores every lead without another AI call.
 */
class LeadScoringService
{
    public const AI_CRITERIA = ['service_relevance', 'software_requirements', 'growth_indicators', 'digital_maturity'];

    public const LABELS = [
        'service_relevance' => "Relevance to Guild's services",
        'software_requirements' => 'Potential software requirements',
        'growth_indicators' => 'Business growth indicators',
        'digital_maturity' => 'Digital maturity & improvement opportunity',
        'decision_maker_availability' => 'Decision-maker contact availability',
        'data_reliability' => 'Data reliability',
    ];

    /** @return array<string, int> */
    public function weights(): array
    {
        $weights = array_map('intval', (array) Settings::get('scoring.weights'));

        return array_intersect_key($weights + array_fill_keys(array_keys(self::LABELS), 0), self::LABELS);
    }

    public function total(array $criteria, ?array $weights = null): int
    {
        $weights ??= $this->weights();
        $sum = array_sum($weights);
        if ($sum <= 0) {
            return 0;
        }
        $points = 0;
        foreach ($weights as $key => $w) {
            $points += $w * (int) ($criteria[$key] ?? 0);
        }

        return (int) round($points / $sum);
    }

    /** Deterministic criteria (PLAN §4.7). */
    public function computed(Company $company): array
    {
        return [
            'decision_maker_availability' => $this->decisionMakerAvailability($company),
            'data_reliability' => $this->dataReliability($company),
        ];
    }

    private function decisionMakerAvailability(Company $company): int
    {
        $contacts = Contact::where('company_id', $company->id)->where('contact_role', '!=', ContactRole::Other->value)->with('emails')->get();
        $good = fn (Contact $c) => $c->emails->contains(fn ($e) => in_array($e->classification, [EmailClassification::Published, EmailClassification::Verified], true));
        $inferred = fn (Contact $c) => $c->emails->contains(fn ($e) => $e->classification === EmailClassification::Inferred);
        $primary = $contacts->firstWhere('is_primary', true) ?? $contacts->sortBy('priority')->first();
        $general = filled($company->general_email) || $company->emails()->whereNull('contact_id')->exists();

        return match (true) {
            $primary && $good($primary) => 100,
            $contacts->contains($good) => 80,
            $primary && $inferred($primary) => 65,
            $contacts->isNotEmpty() && $general => 50,
            $contacts->isNotEmpty() => 40,
            $general => 25,
            default => 0,
        };
    }

    private function dataReliability(Company $company): int
    {
        $prov = DataProvenance::where('entity_type', $company->getMorphClass())->where('entity_id', $company->id);
        $sources = (clone $prov)->whereNotNull('data_source_id')->distinct()->count('data_source_id');
        $confidence = (float) ((clone $prov)->whereNotNull('confidence')->avg('confidence') ?? 50);

        $score = ($company->last_enriched_at ? 25 : 0)
            + ($company->phone_e164 ? 15 : 0)
            + ($company->address ? 15 : 0)
            + (filled($company->general_email) ? 15 : 0)
            + min(15, $sources * 8)
            + (int) round(15 * min(1, $confidence / 100));

        return min(100, $score);
    }

    /**
     * Store a qualification result as the company's current score.
     *
     * @param  list<string>  $knownUrls  URLs the AI was given; facts citing anything else become assumptions
     */
    public function store(Company $company, AiResult $result, AiTaskType $type, array $knownUrls): LeadScore
    {
        $d = $result->data;
        $criteria = [];
        foreach (self::AI_CRITERIA as $key) {
            $criteria[$key] = max(0, min(100, (int) ($d['scores'][$key] ?? 0)));
        }
        $criteria += $this->computed($company);

        // Facts must cite a page we actually provided; anything else is kept, but as an assumption.
        $known = array_flip(array_map([$this, 'urlKey'], $knownUrls));
        $facts = [];
        $assumptions = array_values(array_filter(array_map('trim', (array) ($d['assumptions'] ?? []))));
        foreach ((array) ($d['facts'] ?? []) as $fact) {
            $statement = trim((string) ($fact['statement'] ?? ''));
            if ($statement === '') {
                continue;
            }
            $url = (string) ($fact['source_url'] ?? '');
            isset($known[$this->urlKey($url)]) ? $facts[] = ['statement' => $statement, 'source_url' => $url] : $assumptions[] = $statement;
        }

        $weights = $this->weights();

        return DB::transaction(function () use ($company, $result, $type, $d, $criteria, $facts, $assumptions, $weights) {
            LeadScore::where('company_id', $company->id)->where('is_current', true)->update(['is_current' => false]);
            $score = LeadScore::create([
                'company_id' => $company->id,
                'total' => $this->total($criteria, $weights),
                'criteria' => $criteria,
                'weights' => $weights,
                'suitability' => $d['suitability'] ?? null,
                'requirements' => array_slice(array_values((array) ($d['requirements'] ?? [])), 0, 10),
                'challenges' => array_slice(array_values((array) ($d['challenges'] ?? [])), 0, 10),
                'recommended_service' => mb_substr((string) ($d['recommended_service'] ?? ''), 0, 190) ?: null,
                'reasoning' => $d['reasoning'] ?? null,
                'outreach_angle' => $d['outreach_angle'] ?? null,
                'facts' => $facts,
                'assumptions' => array_slice($assumptions, 0, 20),
                'source_urls' => array_values(array_unique(array_column($facts, 'source_url'))),
                'task_type' => $type->value,
                'provider' => $result->provider->value,
                'model' => $result->model,
                'prompt_version' => $result->promptVersion,
                'ai_usage_log_id' => $result->log->id,
                'is_current' => true,
            ]);
            $company->forceFill(['opportunity_score' => $score->total])->saveQuietly();

            return $score;
        });
    }

    /** Re-apply the current weights (and recompute the deterministic criteria) without calling the AI. */
    public function rescoreAll(): int
    {
        $weights = $this->weights();
        $n = 0;
        LeadScore::where('is_current', true)->with('company')->chunkById(200, function ($scores) use ($weights, &$n) {
            foreach ($scores as $score) {
                if (! $score->company) {
                    continue;
                }
                $criteria = array_merge($score->criteria, $this->computed($score->company));
                $total = $this->total($criteria, $weights);
                $score->update(['criteria' => $criteria, 'weights' => $weights, 'total' => $total]);
                $score->company->forceFill(['opportunity_score' => $total])->saveQuietly();
                $n++;
            }
        });

        return $n;
    }

    private function urlKey(string $url): string
    {
        return rtrim(strtolower(preg_replace('#^https?://(www\.)?#i', '', trim($url))), '/');
    }
}
