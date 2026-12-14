<?php

namespace App\Services\Discovery;

use App\Models\DataSource;
use App\Services\Crawler\DomainThrottle;
use App\Services\Crawler\HttpResponse;
use App\Services\Crawler\RobotsService;
use App\Services\Crawler\SafeHttpClient;
use RuntimeException;

/**
 * Every discovery request goes through here: robots.txt (for crawled pages),
 * per-domain throttle using the source's crawl delay and daily cap, then the SSRF-safe client.
 */
class Fetcher
{
    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly RobotsService $robots,
        private readonly DomainThrottle $throttle,
    ) {}

    public function get(string $url, DataSource $source, bool $obeyRobots = true, array $headers = []): HttpResponse
    {
        $host = $this->prepare($url, $source, $obeyRobots);

        return $this->checked($this->http->get($url, $headers), $host);
    }

    public function postForm(string $url, array $form, DataSource $source, array $headers = []): HttpResponse
    {
        $host = $this->prepare($url, $source, false);

        return $this->checked($this->http->postForm($url, $form, $headers), $host);
    }

    private function prepare(string $url, DataSource $source, bool $obeyRobots): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($obeyRobots && ! $this->robots->isAllowed($url)) {
            throw new RobotsDisallowedException("robots.txt disallows {$url}");
        }
        $delay = max((float) $source->crawl_delay_seconds, (float) ($obeyRobots ? $this->robots->crawlDelay($host) : 0));
        $this->throttle->acquire($host, $delay, $source->max_pages_per_day ?: null);

        return $host;
    }

    private function checked(HttpResponse $res, string $host): HttpResponse
    {
        if ($res->status === 429 || $res->status >= 500) {
            throw new RuntimeException("{$host} returned HTTP {$res->status}");
        }

        return $res;
    }
}
