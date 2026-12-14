<?php

namespace App\Services\Discovery\Adapters;

use App\Enums\ContactRole;
use App\Enums\ExtractionMethod;
use App\Models\DataSource;
use App\Models\DiscoveryTask;
use App\Models\LeadListCriteria;
use App\Services\Discovery\AdapterResult;
use App\Services\Discovery\DiscoveryAdapter;
use App\Services\Discovery\Fetcher;
use App\Services\Discovery\TaskSpec;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * UK Companies House public register API (free key). Finds active companies by SIC code and
 * location, then officers (directors) and persons with significant control (owners).
 */
class CompaniesHouseAdapter implements DiscoveryAdapter
{
    public const BASE = 'https://api.company-information.service.gov.uk';

    private const PAGE_SIZE = 100;

    private const MAX_RESULTS = 5000; // API limit for advanced search

    public function __construct(private readonly Fetcher $fetcher) {}

    public function key(): string
    {
        return 'companies_house';
    }

    public function unsupportedReason(LeadListCriteria $criteria, DataSource $source): ?string
    {
        return match (true) {
            $criteria->country_code !== 'GB' => 'Companies House only covers the United Kingdom.',
            blank(config('guild.sources.companies_house_api_key')) => 'Set COMPANIES_HOUSE_API_KEY in .env to use Companies House.',
            ! $criteria->category?->sic_codes => 'Choose a business category with SIC codes (e.g. Restaurants, Digital Agencies).',
            default => null,
        };
    }

    public function seed(LeadListCriteria $criteria, DataSource $source): array
    {
        return [new TaskSpec('search', [
            'sic_codes' => implode(',', (array) $criteria->category->sic_codes),
            'location' => $criteria->city ?: $criteria->region,
            'start_index' => 0,
        ])];
    }

    public function run(DiscoveryTask $task, LeadListCriteria $criteria, DataSource $source): AdapterResult
    {
        return match ($task->type) {
            'search' => $this->search($task->payload, $source),
            'officers' => $this->officers($task->payload, $source),
            'psc' => $this->psc($task->payload, $source),
            default => throw new RuntimeException("Unknown task type {$task->type}"),
        };
    }

    private function search(array $p, DataSource $source): AdapterResult
    {
        $query = array_filter([
            'company_status' => 'active',
            'sic_codes' => $p['sic_codes'],
            'location' => $p['location'] ?? null,
            'size' => self::PAGE_SIZE,
            'start_index' => (int) $p['start_index'],
        ], fn ($v) => $v !== null && $v !== '');
        $data = $this->api('/advanced-search/companies?'.http_build_query($query), $source);

        $candidates = [];
        $followUps = [];
        foreach ($data['items'] ?? [] as $item) {
            $company = $this->companyFields($item);
            if (! $company) {
                continue;
            }
            $candidates[] = $company + ['contacts' => []];
            $followUps[] = new TaskSpec('officers', ['company' => $company]);
            $followUps[] = new TaskSpec('psc', ['company' => $company]);
        }

        $next = (int) $p['start_index'] + self::PAGE_SIZE;
        if ($next < min((int) ($data['hits'] ?? 0), self::MAX_RESULTS) && ! empty($data['items'])) {
            $followUps[] = new TaskSpec('search', ['start_index' => $next] + $p);
        }

        return new AdapterResult($candidates, $followUps);
    }

    /** Directors → contacts on the same company (matched again by CompanyResolver). */
    private function officers(array $p, DataSource $source): AdapterResult
    {
        $company = $p['company'];
        $data = $this->api('/company/'.rawurlencode($company['raw']['company_number']).'/officers?items_per_page=35', $source);

        $contacts = [];
        foreach ($data['items'] ?? [] as $o) {
            if (! empty($o['resigned_on']) || ! in_array($o['officer_role'] ?? '', ['director', 'llp-member', 'llp-designated-member'], true)) {
                continue;
            }
            $contacts[] = [
                'full_name' => $this->personName((string) ($o['name'] ?? '')),
                'job_title' => Str::of($o['occupation'] ?? '')->isNotEmpty() ? 'Director ('.Str::title($o['occupation']).')' : 'Director',
                'contact_role' => ContactRole::Management->value,
            ];
        }

        return new AdapterResult([$company + ['contacts' => $contacts, 'confidence' => 90]]);
    }

    /** Persons with significant control holding shares/voting rights → business owners. */
    private function psc(array $p, DataSource $source): AdapterResult
    {
        $company = $p['company'];
        $data = $this->api('/company/'.rawurlencode($company['raw']['company_number']).'/persons-with-significant-control', $source);

        $contacts = [];
        foreach ($data['items'] ?? [] as $psc) {
            if (! empty($psc['ceased_on']) || ($psc['kind'] ?? '') !== 'individual-person-with-significant-control') {
                continue;
            }
            $natures = implode(' ', (array) ($psc['natures_of_control'] ?? []));
            $isOwner = str_contains($natures, 'ownership-of-shares') || str_contains($natures, 'voting-rights');
            $name = $psc['name_elements'] ?? null;
            $full = $name ? trim(($name['forename'] ?? '').' '.($name['middle_name'] ?? '').' '.($name['surname'] ?? '')) : (string) ($psc['name'] ?? '');
            $contacts[] = [
                'full_name' => Str::title(preg_replace('/^(mr|mrs|ms|miss|dr)\.?\s+/i', '', $full)),
                'job_title' => $isOwner ? 'Owner (significant control)' : 'Person with significant control',
                'contact_role' => $isOwner ? ContactRole::Owner->value : ContactRole::Management->value,
            ];
        }

        return new AdapterResult([$company + ['contacts' => $contacts, 'confidence' => 90]]);
    }

    private function companyFields(array $item): ?array
    {
        if (empty($item['company_name']) || empty($item['company_number'])) {
            return null;
        }
        $addr = $item['registered_office_address'] ?? [];

        return [
            'name' => $this->companyName($item['company_name']),
            'registered_name' => $item['company_name'],
            'country_code' => 'GB',
            'city' => isset($addr['locality']) ? Str::title($addr['locality']) : null,
            'region' => $addr['region'] ?? null,
            'address' => trim(($addr['address_line_1'] ?? '').' '.($addr['address_line_2'] ?? '')) ?: null,
            'postal_code' => $addr['postal_code'] ?? null,
            'business_status' => 'active',
            'source_url' => 'https://find-and-update.company-information.service.gov.uk/company/'.$item['company_number'],
            'method' => ExtractionMethod::Api->value,
            'confidence' => 90,
            'raw' => [
                'company_number' => $item['company_number'],
                'sic_codes' => $item['sic_codes'] ?? [],
                'date_of_creation' => $item['date_of_creation'] ?? null,
            ],
        ];
    }

    /** "ACME DIGITAL LTD" → "Acme Digital Ltd" (keeps short all-caps tokens such as "UK"). */
    private function companyName(string $name): string
    {
        return collect(explode(' ', Str::lower($name)))
            ->map(fn ($w) => in_array($w, ['uk', 'llp', 'plc', 'cic', 'it'], true) ? Str::upper($w) : Str::ucfirst($w))
            ->implode(' ');
    }

    /** "SMITH, John Andrew" → "John Andrew Smith" */
    private function personName(string $name): string
    {
        if (str_contains($name, ',')) {
            [$surname, $given] = array_map('trim', explode(',', $name, 2));
            $name = $given.' '.$surname;
        }

        return Str::title(Str::lower(trim($name)));
    }

    private function api(string $path, DataSource $source): array
    {
        $key = (string) config('guild.sources.companies_house_api_key');
        $res = $this->fetcher->get(self::BASE.$path, $source, obeyRobots: false, headers: [
            'Authorization' => 'Basic '.base64_encode($key.':'),
            'Accept' => 'application/json',
        ]);
        if ($res->status === 404) {
            return ['items' => []];
        }
        if (! $res->ok()) {
            throw new RuntimeException("Companies House returned HTTP {$res->status}");
        }

        return (array) $res->json();
    }
}
