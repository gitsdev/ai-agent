<?php

namespace App\Services\Discovery\Adapters;

use App\Enums\ExtractionMethod;
use App\Models\DataSource;
use App\Models\DiscoveryTask;
use App\Models\LeadListCriteria;
use App\Services\Discovery\AdapterResult;
use App\Services\Discovery\DiscoveryAdapter;
use App\Services\Discovery\Fetcher;
use App\Services\Discovery\TaskSpec;
use RuntimeException;

/** Wikidata (CC0): companies in a country whose name matches the list keywords, with founders/CEOs. */
class WikidataAdapter implements DiscoveryAdapter
{
    public const ENDPOINT = 'https://query.wikidata.org/sparql';

    private const PAGE = 200;

    public function __construct(private readonly Fetcher $fetcher) {}

    public function key(): string
    {
        return 'wikidata';
    }

    public function unsupportedReason(LeadListCriteria $criteria, DataSource $source): ?string
    {
        return empty($criteria->keywords) ? 'Wikidata search needs at least one keyword on the lead list.' : null;
    }

    public function seed(LeadListCriteria $criteria, DataSource $source): array
    {
        return [new TaskSpec('sparql', ['offset' => 0])];
    }

    public function run(DiscoveryTask $task, LeadListCriteria $criteria, DataSource $source): AdapterResult
    {
        $offset = (int) ($task->payload['offset'] ?? 0);
        $res = $this->fetcher->get(
            self::ENDPOINT.'?'.http_build_query(['query' => $this->sparql($criteria, $offset), 'format' => 'json']),
            $source, obeyRobots: false, headers: ['Accept' => 'application/sparql-results+json'],
        );
        if (! $res->ok()) {
            throw new RuntimeException("Wikidata returned HTTP {$res->status}");
        }
        $rows = $res->json()['results']['bindings'] ?? [];

        $byItem = [];
        foreach ($rows as $r) {
            $id = $r['item']['value'] ?? null;
            if (! $id) {
                continue;
            }
            $byItem[$id] ??= [
                'name' => $r['itemLabel']['value'] ?? null,
                'website' => $r['website']['value'] ?? null,
                'country_code' => $criteria->country_code,
                'city' => $r['hqLabel']['value'] ?? null,
                'contacts' => [],
                'business_status' => 'active',
                'source_url' => $id,
                'method' => ExtractionMethod::Api->value,
                'confidence' => 60,
            ];
            foreach (['founderLabel' => 'Founder', 'ceoLabel' => 'CEO'] as $field => $title) {
                $name = $r[$field]['value'] ?? null;
                if ($name && ! preg_match('/^Q\d+$/', $name)) {
                    $byItem[$id]['contacts'][$title.$name] = ['full_name' => $name, 'job_title' => $title];
                }
            }
        }

        $candidates = array_values(array_map(function ($c) {
            $c['contacts'] = array_values($c['contacts']);

            return $c;
        }, array_filter($byItem, fn ($c) => $c['name'] && ! preg_match('/^Q\d+$/', $c['name']))));

        $followUps = count($rows) >= self::PAGE ? [new TaskSpec('sparql', ['offset' => $offset + self::PAGE])] : [];

        return new AdapterResult($candidates, $followUps);
    }

    private function sparql(LeadListCriteria $criteria, int $offset): string
    {
        $cc = preg_replace('/[^A-Z]/', '', $criteria->country_code);
        $conds = [];
        foreach ((array) $criteria->keywords as $k) {
            $k = strtolower(preg_replace('/[^\p{L}\p{N} &\-]/u', '', (string) $k));
            if ($k !== '') {
                $conds[] = 'CONTAINS(LCASE(?label), "'.addslashes($k).'")';
            }
        }
        $filter = $conds ? 'FILTER('.implode(' || ', $conds).')' : '';
        $limit = self::PAGE;

        return <<<SPARQL
SELECT ?item ?itemLabel ?website ?hqLabel ?founderLabel ?ceoLabel WHERE {
  VALUES ?type { wd:Q4830453 wd:Q6881511 wd:Q783794 wd:Q891723 }
  ?country wdt:P297 "{$cc}" .
  ?item wdt:P31 ?type ; wdt:P17 ?country ; wdt:P856 ?website ; rdfs:label ?label .
  FILTER(LANG(?label) = "en") {$filter}
  FILTER NOT EXISTS { ?item wdt:P576 ?dissolved }
  OPTIONAL { ?item wdt:P159 ?hq . }
  OPTIONAL { ?item wdt:P112 ?founder . }
  OPTIONAL { ?item wdt:P169 ?ceo . }
  SERVICE wikibase:label { bd:serviceParam wikibase:language "en". }
}
ORDER BY ?item
LIMIT {$limit} OFFSET {$offset}
SPARQL;
    }
}
