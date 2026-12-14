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

/**
 * OpenStreetMap via the Overpass API (open data, ODbL: attribution shown in the UI).
 * Large areas are split into administrative sub-areas so each query stays small.
 */
class OverpassAdapter implements DiscoveryAdapter
{
    public const DEFAULT_ENDPOINT = 'https://overpass-api.de/api/interpreter';

    /** Admin level used to split a whole country into sub-areas (default 4). */
    private const SPLIT_LEVELS = ['GB' => 6, 'US' => 6, 'FR' => 6, 'DE' => 5, 'IT' => 6, 'ES' => 6];

    public function __construct(private readonly Fetcher $fetcher) {}

    public function key(): string
    {
        return 'overpass';
    }

    public function unsupportedReason(LeadListCriteria $criteria, DataSource $source): ?string
    {
        if (! $criteria->category?->osm_tags) {
            return 'Choose a business category that has an OpenStreetMap mapping (e.g. Restaurants, Cafes, Hotels).';
        }

        return null;
    }

    public function seed(LeadListCriteria $criteria, DataSource $source): array
    {
        if ($criteria->city || $criteria->region) {
            return [new TaskSpec('query', ['area_name' => $criteria->city ?: $criteria->region])];
        }

        return [new TaskSpec('areas', [])];
    }

    public function run(DiscoveryTask $task, LeadListCriteria $criteria, DataSource $source): AdapterResult
    {
        return $task->type === 'areas'
            ? $this->areas($criteria, $source)
            : $this->query($task->payload, $criteria, $source);
    }

    private function areas(LeadListCriteria $criteria, DataSource $source): AdapterResult
    {
        $cc = $criteria->country_code;
        $level = (int) (($source->config['split_levels'][$cc] ?? null) ?? self::SPLIT_LEVELS[$cc] ?? 4);
        $ql = "[out:json][timeout:25];\narea[\"ISO3166-1\"=\"{$cc}\"][admin_level=2]->.c;\n"
            ."rel(area.c)[boundary=administrative][admin_level={$level}];\nout tags;";
        $data = $this->call($ql, $source);

        $specs = [];
        foreach ($data['elements'] ?? [] as $el) {
            if (($el['type'] ?? '') === 'relation' && ! empty($el['id'])) {
                $specs[] = new TaskSpec('query', [
                    'area_id' => 3600000000 + (int) $el['id'],
                    'area_name' => $el['tags']['name:en'] ?? $el['tags']['name'] ?? null,
                ]);
            }
        }
        // Small countries (e.g. Singapore) may have no sub-areas: query the whole country.
        if (! $specs) {
            $specs[] = new TaskSpec('query', ['whole_country' => true]);
        }

        return new AdapterResult([], $specs);
    }

    private function query(array $payload, LeadListCriteria $criteria, DataSource $source): AdapterResult
    {
        $cc = $criteria->country_code;
        $max = (int) ($source->config['max_results_per_query'] ?? 500);

        if (! empty($payload['area_id'])) {
            $area = 'area(id:'.(int) $payload['area_id'].')->.a;';
        } elseif (! empty($payload['area_name'])) {
            $name = $this->escape((string) $payload['area_name']);
            $area = "area[\"ISO3166-1\"=\"{$cc}\"][admin_level=2]->.c;\n"
                ."rel(area.c)[boundary=administrative][\"name\"=\"{$name}\"];\nmap_to_area->.a;";
        } else {
            $area = "area[\"ISO3166-1\"=\"{$cc}\"][admin_level=2]->.a;";
        }

        $filters = $this->keywordFilter($criteria->keywords ?? []);
        $statements = [];
        foreach ($this->tagSelectors((array) $criteria->category->osm_tags) as $selector) {
            $statements[] = "  nwr{$selector}[\"name\"]{$filters}(area.a);";
        }
        $ql = "[out:json][timeout:25];\n{$area}\n(\n".implode("\n", $statements)."\n);\nout center tags {$max};";

        $data = $this->call($ql, $source);
        $candidates = [];
        foreach ($data['elements'] ?? [] as $el) {
            if ($c = $this->toCandidate($el, $cc, $payload['area_name'] ?? null)) {
                $candidates[] = $c;
            }
        }

        return new AdapterResult($candidates);
    }

    /** @return list<string> e.g. ['["amenity"="restaurant"]', '["shop"]'] */
    private function tagSelectors(array $tags): array
    {
        $out = [];
        foreach ($tags as $key => $values) {
            foreach ((array) $values as $value) {
                $out[] = $value === '*'
                    ? '["'.$this->escape($key).'"]'
                    : '["'.$this->escape($key).'"="'.$this->escape($value).'"]';
            }
        }

        return $out;
    }

    private function keywordFilter(array $keywords): string
    {
        $keywords = array_filter(array_map(fn ($k) => preg_quote(trim($k), '/'), $keywords));
        if (! $keywords) {
            return '';
        }

        return '["name"~"'.$this->escape(implode('|', $keywords)).'",i]';
    }

    private function toCandidate(array $el, string $cc, ?string $areaName): ?array
    {
        $t = $el['tags'] ?? [];
        if (empty($t['name']) || isset($t['disused:amenity']) || isset($t['abandoned:amenity'])) {
            return null;
        }
        $street = trim(($t['addr:housenumber'] ?? '').' '.($t['addr:street'] ?? ''));
        $social = array_values(array_filter([$t['contact:facebook'] ?? null, $t['contact:instagram'] ?? null, $t['facebook'] ?? null]));

        return [
            'name' => $t['name'],
            'website' => $t['website'] ?? $t['contact:website'] ?? $t['url'] ?? null,
            'country_code' => $cc,
            'city' => $t['addr:city'] ?? $areaName,
            'region' => $t['addr:state'] ?? null,
            'address' => $street !== '' ? $street : null,
            'postal_code' => $t['addr:postcode'] ?? null,
            'phone' => $t['phone'] ?? $t['contact:phone'] ?? null,
            'email' => $t['email'] ?? $t['contact:email'] ?? null,
            'social_links' => $social,
            'source_url' => "https://www.openstreetmap.org/{$el['type']}/{$el['id']}",
            'method' => ExtractionMethod::Api->value,
            'confidence' => 70,
            'raw' => ['osm' => "{$el['type']}/{$el['id']}", 'cuisine' => $t['cuisine'] ?? null, 'opening_hours' => $t['opening_hours'] ?? null],
        ];
    }

    private function call(string $ql, DataSource $source): array
    {
        $endpoint = $source->config['endpoint'] ?? self::DEFAULT_ENDPOINT;
        $res = $this->fetcher->postForm($endpoint, ['data' => $ql], $source, ['Accept' => 'application/json']);
        if (! $res->ok()) {
            throw new RuntimeException("Overpass returned HTTP {$res->status}");
        }
        $data = $res->json();
        if (! is_array($data)) {
            throw new RuntimeException('Overpass returned invalid JSON');
        }
        if (! empty($data['remark']) && str_contains((string) $data['remark'], 'runtime error')) {
            throw new RuntimeException('Overpass: '.$data['remark']);
        }

        return $data;
    }

    private function escape(string $s): string
    {
        return addcslashes($s, "\"\\\n\r");
    }
}
