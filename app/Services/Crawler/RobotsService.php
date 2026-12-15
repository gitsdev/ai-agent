<?php

namespace App\Services\Crawler;

use App\Models\CrawlDomain;
use Throwable;

/**
 * robots.txt compliance with a 24 h cache per host (PRD §11, §17).
 *  - 2xx: parse and obey.   - 4xx: no restrictions.   - 5xx / unreachable: treat as disallow-all.
 */
class RobotsService
{
    public function __construct(private readonly SafeHttpClient $http) {}

    public function isAllowed(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if ($host === '') {
            return false;
        }
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $domain = $this->domainRow($host, ($parts['scheme'] ?? 'https').'://'.$host);

        return match ($domain->robots_state) {
            'missing' => true,
            'unreachable' => false,
            default => (new RobotsTxt((string) $domain->robots_txt))->isAllowed($this->agent(), $path),
        };
    }

    /** Crawl-delay requested by the site, if any (seconds). */
    public function crawlDelay(string $host): ?float
    {
        $row = CrawlDomain::where('domain', strtolower($host))->first();
        if (! $row || $row->robots_state !== 'ok') {
            return null;
        }

        return (new RobotsTxt((string) $row->robots_txt))->crawlDelay($this->agent());
    }

    private function domainRow(string $host, string $origin): CrawlDomain
    {
        $row = CrawlDomain::firstOrCreate(['domain' => $host]);
        $fresh = $row->robots_fetched_at && $row->robots_fetched_at->gt(now()->subHours((int) config('guild.crawler.robots_cache_hours')));
        if ($fresh) {
            return $row;
        }

        try {
            $res = $this->http->get($origin.'/robots.txt', ['Accept' => 'text/plain,*/*;q=0.5']);
            if ($res->ok()) {
                [$state, $body] = ['ok', mb_substr($res->body, 0, 500000)];
            } elseif ($res->status >= 400 && $res->status < 500) {
                [$state, $body] = ['missing', null];
            } else {
                [$state, $body] = ['unreachable', null];
            }
        } catch (BlockedUrlException $e) {
            throw $e;
        } catch (Throwable) {
            [$state, $body] = ['unreachable', null];
        }

        $row->update(['robots_txt' => $body, 'robots_state' => $state, 'robots_fetched_at' => now()]);

        return $row;
    }

    private function agent(): string
    {
        return (string) config('guild.crawler.user_agent');
    }
}
