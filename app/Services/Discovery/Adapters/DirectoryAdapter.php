<?php

namespace App\Services\Discovery\Adapters;

use App\Enums\ExtractionMethod;
use App\Models\DataSource;
use App\Models\DiscoveryTask;
use App\Models\LeadListCriteria;
use App\Services\Crawler\HtmlExtractor;
use App\Services\Discovery\AdapterResult;
use App\Services\Discovery\DiscoveryAdapter;
use App\Services\Discovery\Fetcher;
use App\Services\Discovery\JsonLdMapper;
use App\Services\Discovery\TaskSpec;
use RuntimeException;

/**
 * Approved public directories (associations, exhibitor lists, hospitality directories).
 * Configured per source in data_sources.config:
 *   start_urls: ["https://dir.example.org/members?city={city}"]   placeholders: {city} {region} {keyword} {country}
 *   item_xpath: "//div[@class='member']"                         optional; JSON-LD is used when absent
 *   fields: {"name": ".//h3", "website": ".//a[@class='web']/@href", "phone": "...", "address": "...", "city": "..."}
 *   next_xpath: "//a[@rel='next']/@href"   max_pages: 20
 */
class DirectoryAdapter implements DiscoveryAdapter
{
    public function __construct(private readonly Fetcher $fetcher) {}

    public function key(): string
    {
        return 'directory';
    }

    public function unsupportedReason(LeadListCriteria $criteria, DataSource $source): ?string
    {
        return match (true) {
            empty($source->config['start_urls']) => 'No start URLs are configured for this directory.',
            $source->country_code && $source->country_code !== $criteria->country_code => "This directory only covers {$source->country_code}.",
            default => null,
        };
    }

    public function seed(LeadListCriteria $criteria, DataSource $source): array
    {
        $specs = [];
        $keywords = $criteria->keywords ?: [''];
        foreach ((array) $source->config['start_urls'] as $template) {
            foreach (str_contains($template, '{keyword}') ? $keywords : [''] as $keyword) {
                $url = strtr($template, [
                    '{city}' => rawurlencode((string) $criteria->city),
                    '{region}' => rawurlencode((string) $criteria->region),
                    '{country}' => rawurlencode($criteria->country_code),
                    '{keyword}' => rawurlencode((string) $keyword),
                ]);
                $specs[] = new TaskSpec('page', ['page' => 1], $url);
            }
        }

        return $specs;
    }

    public function run(DiscoveryTask $task, LeadListCriteria $criteria, DataSource $source): AdapterResult
    {
        $url = (string) $task->url;
        $this->assertOnSourceDomain($url, $source);

        $res = $this->fetcher->get($url, $source);
        if (! $res->ok()) {
            throw new RuntimeException("Directory page returned HTTP {$res->status}");
        }
        $html = new HtmlExtractor($res->body, $res->url);
        $cfg = $source->config ?? [];

        $candidates = ! empty($cfg['item_xpath'])
            ? $this->fromXpath($html, $cfg, $criteria->country_code, $res->url)
            : array_map(fn ($org) => JsonLdMapper::candidate($org, $res->url, $criteria->country_code, $html->absolute(...)), $html->organizations());

        $followUps = [];
        $page = (int) ($task->payload['page'] ?? 1);
        if (! empty($cfg['next_xpath']) && $page < (int) ($cfg['max_pages'] ?? 20)) {
            $next = $html->absolute($html->value($cfg['next_xpath']));
            if ($next && $next !== $url && $this->onSourceDomain($next, $source)) {
                $followUps[] = new TaskSpec('page', ['page' => $page + 1], $next);
            }
        }

        return new AdapterResult($candidates, $followUps);
    }

    private function fromXpath(HtmlExtractor $html, array $cfg, string $country, string $pageUrl): array
    {
        $out = [];
        foreach ($html->nodes($cfg['item_xpath']) as $node) {
            $f = [];
            foreach ((array) ($cfg['fields'] ?? []) as $field => $expr) {
                $f[$field] = $html->value($expr, $node);
            }
            if (empty($f['name'])) {
                continue;
            }
            $out[] = [
                'name' => $f['name'],
                'website' => isset($f['website']) ? $html->absolute($f['website']) : null,
                'phone' => $f['phone'] ?? null,
                'email' => isset($f['email']) ? preg_replace('/^mailto:/i', '', $f['email']) : null,
                'address' => $f['address'] ?? null,
                'city' => $f['city'] ?? null,
                'postal_code' => $f['postal_code'] ?? null,
                'country_code' => $country,
                'source_url' => $pageUrl,
                'method' => ExtractionMethod::HtmlRule->value,
                'confidence' => 70,
            ];
        }

        return $out;
    }

    private function onSourceDomain(string $url, DataSource $source): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $domain = strtolower((string) $source->domain);

        return $domain !== '' && ($host === $domain || str_ends_with($host, '.'.$domain));
    }

    private function assertOnSourceDomain(string $url, DataSource $source): void
    {
        if (! $this->onSourceDomain($url, $source)) {
            throw new RuntimeException("URL is outside the approved source domain {$source->domain}.");
        }
    }
}
