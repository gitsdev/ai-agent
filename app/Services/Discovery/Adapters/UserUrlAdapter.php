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
 * URLs supplied by users on a lead list (PRD §4.1): a company website or a listing page.
 * Uses structured data first; otherwise treats the page as one company's website.
 * robots.txt, throttling and the SSRF guard still apply.
 */
class UserUrlAdapter implements DiscoveryAdapter
{
    public function __construct(private readonly Fetcher $fetcher) {}

    public function key(): string
    {
        return 'user_url';
    }

    public function unsupportedReason(LeadListCriteria $criteria, DataSource $source): ?string
    {
        return empty($criteria->source_urls) ? 'No source URLs on this list.' : null;
    }

    public function seed(LeadListCriteria $criteria, DataSource $source): array
    {
        return array_map(fn ($url) => new TaskSpec('page', [], $url), array_values((array) $criteria->source_urls));
    }

    public function run(DiscoveryTask $task, LeadListCriteria $criteria, DataSource $source): AdapterResult
    {
        $res = $this->fetcher->get((string) $task->url, $source);
        if (! $res->ok()) {
            throw new RuntimeException("Page returned HTTP {$res->status}");
        }
        if (! str_contains($res->contentType(), 'html') && $res->contentType() !== '') {
            throw new RuntimeException('Not an HTML page ('.$res->contentType().')');
        }

        $html = new HtmlExtractor($res->body, $res->url);
        $orgs = $html->organizations();

        if (count($orgs) > 1) {
            return new AdapterResult(array_map(
                fn ($o) => JsonLdMapper::candidate($o, $res->url, $criteria->country_code, $html->absolute(...)), $orgs));
        }

        $origin = parse_url($res->url, PHP_URL_SCHEME).'://'.parse_url($res->url, PHP_URL_HOST);
        if (count($orgs) === 1) {
            $c = JsonLdMapper::candidate($orgs[0], $res->url, $criteria->country_code, $html->absolute(...));
            $c['website'] ??= $origin;
        } else {
            $name = $html->meta('og:site_name') ?? $this->titleName($html->title());
            if (! $name) {
                return new AdapterResult;
            }
            $c = [
                'name' => $name,
                'website' => $origin,
                'country_code' => $criteria->country_code,
                'description' => $html->meta('description') ?? $html->meta('og:description'),
                'phone' => $html->phones()[0] ?? null,
                'source_url' => $res->url,
                'method' => ExtractionMethod::HtmlRule->value,
                'confidence' => 50,
            ];
        }
        // Published emails on the page belong to the company's general inbox.
        $c['email'] ??= $html->emails()[0] ?? null;

        return new AdapterResult([$c]);
    }

    /** "Home | Acme Bistro" → "Acme Bistro" (picks the part that is not a generic page word). */
    private function titleName(?string $title): ?string
    {
        if (! $title) {
            return null;
        }
        $parts = array_map('trim', preg_split('/\s[|\-–—:]\s/u', $title));
        $generic = '/^(home|homepage|welcome|about( us)?|contact( us)?|menu|official (site|website))$/i';
        foreach ($parts as $p) {
            if ($p !== '' && ! preg_match($generic, $p)) {
                return mb_substr($p, 0, 190);
            }
        }

        return null;
    }
}
