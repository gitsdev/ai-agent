<?php

namespace App\Services\Leads;

use App\Enums\ReviewStatus;
use App\Models\Company;
use App\Services\Provenance\ProvenanceRecorder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Finds or creates the single central record for a business (PRD §7.4, §15).
 *
 * Match order: registrable domain → phone (same country) → normalized name + country + city.
 * On a match, only empty fields are filled; existing data is never overwritten.
 */
class CompanyResolver
{
    /** Fields that may be filled from incoming data. */
    private const FILLABLE = [
        'name', 'registered_name', 'website', 'industry_id', 'business_category_id', 'region', 'city', 'address',
        'postal_code', 'phone_e164', 'general_email', 'description', 'linkedin_url',
    ];

    public function __construct(
        private readonly Normalizer $normalizer,
        private readonly ProvenanceRecorder $provenance,
        private readonly DuplicateDetector $duplicates,
    ) {}

    /**
     * @param  array<string, mixed>  $data  raw attributes: name, country_code, website, phone, city, …
     * @return array{0: Company, 1: bool} [company, wasCreated]
     */
    public function resolve(array $data, ProvenanceContext $ctx): array
    {
        $attrs = $this->prepare($data);

        return DB::transaction(function () use ($attrs, $ctx) {
            $existing = $this->findMatch($attrs);
            if ($existing) {
                return [$this->fillBlanks($existing, $attrs, $ctx), false];
            }

            try {
                $company = DB::transaction(fn () => Company::create($attrs + [
                    'review_status' => ReviewStatus::Pending->value,
                    'created_by' => $ctx->userId,
                ]));
            } catch (UniqueConstraintViolationException) {
                // Another process created the same domain concurrently: use that record.
                $company = Company::where('primary_domain', $attrs['primary_domain'])->firstOrFail();

                return [$this->fillBlanks($company, $attrs, $ctx), false];
            }

            $this->provenance->recordMany(
                $company,
                array_intersect_key($attrs, array_flip([...self::FILLABLE, 'country_code'])),
                $ctx->method, $ctx->sourceUrl, $ctx->dataSourceId, $ctx->confidence,
            );

            // Similar names in the same city are flagged for review, never merged automatically.
            $this->duplicates->check($company);

            return [$company, true];
        });
    }

    /** @param array<string, mixed> $attrs prepared attributes */
    public function findMatch(array $attrs): ?Company
    {
        if (! empty($attrs['primary_domain'])) {
            if ($c = Company::where('primary_domain', $attrs['primary_domain'])->lockForUpdate()->first()) {
                return $c;
            }
        }
        if (! empty($attrs['phone_e164'])) {
            if ($c = Company::where('phone_e164', $attrs['phone_e164'])->where('country_code', $attrs['country_code'])->lockForUpdate()->first()) {
                return $c;
            }
        }

        // Name match only when the incoming record has no conflicting domain.
        return Company::where('dedupe_key', $attrs['dedupe_key'])
            ->where(fn ($q) => $q->whereNull('primary_domain')->when(
                ! empty($attrs['primary_domain']),
                fn ($q) => $q->orWhere('primary_domain', $attrs['primary_domain']),
                fn ($q) => $q->orWhereNotNull('primary_domain'),
            ))
            ->lockForUpdate()
            ->first();
    }

    /** @return array<string, mixed> */
    public function prepare(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $country = strtoupper(trim((string) ($data['country_code'] ?? '')));
        if ($name === '' || strlen($country) !== 2) {
            throw new InvalidArgumentException('A company needs a name and a 2-letter country code.');
        }

        $normalized = $this->normalizer->companyName($name);
        $city = $this->clean($data['city'] ?? null);
        $website = $this->normalizer->website($data['website'] ?? null);
        $domain = $this->normalizer->domain($data['website'] ?? null);

        return array_filter([
            'name' => $name,
            'normalized_name' => $normalized,
            'registered_name' => $this->clean($data['registered_name'] ?? null),
            'website' => $domain ? $website : null,
            'primary_domain' => $domain,
            'industry_id' => $data['industry_id'] ?? null,
            'business_category_id' => $data['business_category_id'] ?? null,
            'country_code' => $country,
            'region' => $this->clean($data['region'] ?? null),
            'city' => $city,
            'address' => $this->clean($data['address'] ?? null),
            'postal_code' => $this->clean($data['postal_code'] ?? null),
            'phone_e164' => $this->normalizer->phone($data['phone'] ?? null, $country),
            'general_email' => $this->normalizer->email($data['general_email'] ?? null),
            'description' => $this->clean($data['description'] ?? null),
            'linkedin_url' => $this->clean($data['linkedin_url'] ?? null),
            'dedupe_key' => $this->normalizer->dedupeKey($normalized, $country, $city),
        ], fn ($v) => $v !== null && $v !== '');
    }

    private function fillBlanks(Company $company, array $attrs, ProvenanceContext $ctx): Company
    {
        $filled = [];
        foreach (self::FILLABLE as $field) {
            if (! empty($attrs[$field]) && blank($company->{$field})) {
                $filled[$field] = $attrs[$field];
            }
        }
        if (! empty($attrs['primary_domain']) && blank($company->primary_domain)
            && ! Company::where('primary_domain', $attrs['primary_domain'])->exists()) {
            $filled['primary_domain'] = $attrs['primary_domain'];
        }

        if ($filled) {
            $company->fill($filled)->save();
            $this->provenance->recordMany($company, $filled, $ctx->method, $ctx->sourceUrl, $ctx->dataSourceId, $ctx->confidence);
        }

        return $company;
    }

    private function clean(mixed $v): ?string
    {
        $v = trim(preg_replace('/\s+/', ' ', (string) $v));

        return $v === '' ? null : $v;
    }
}
