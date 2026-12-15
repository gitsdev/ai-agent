<?php

namespace App\Services\Crawler;

/**
 * The only HTTP client discovery code may use (PLAN §4.3):
 * SSRF-guarded, IP-pinned, manual redirect handling with re-validation on every hop,
 * strict timeouts, body size cap and an identifying User-Agent.
 */
class SafeHttpClient
{
    public function __construct(
        private readonly UrlGuard $guard,
        private readonly HttpTransport $transport,
    ) {}

    /** @param array<string, string> $headers */
    public function get(string $url, array $headers = []): HttpResponse
    {
        return $this->request('GET', $url, $headers);
    }

    /** @param array<string, string> $form */
    public function postForm(string $url, array $form, array $headers = []): HttpResponse
    {
        return $this->request('POST', $url, $headers + ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query($form));
    }

    /** @param array<string, string> $headers */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $cfg = config('guild.crawler');
        $headers += [
            'User-Agent' => (string) $cfg['user_agent'],
            'Accept' => 'text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.5',
            'Accept-Language' => 'en;q=0.9,*;q=0.5',
        ];

        $hops = 0;
        while (true) {
            $target = $this->guard->check($url);
            $response = $this->transport->send(
                $method, $target, $headers, $body,
                (int) $cfg['max_body_bytes'], (int) $cfg['connect_timeout'], (int) $cfg['timeout'],
            );

            if (! in_array($response->status, [301, 302, 303, 307, 308], true)) {
                return $response;
            }
            if (++$hops > (int) $cfg['max_redirects']) {
                throw new BlockedUrlException('Too many redirects.');
            }
            $location = $response->header('location');
            if (! $location) {
                return $response;
            }
            $url = self::resolveUrl($url, $location);
            if (in_array($response->status, [301, 302, 303], true)) {
                $method = 'GET';
                $body = null;
            }
        }
    }

    /** Resolve a (possibly relative) URL against a base URL. */
    public static function resolveUrl(string $base, string $relative): string
    {
        $relative = trim($relative);
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $relative)) {
            return $relative;
        }
        $b = parse_url($base);
        $origin = $b['scheme'].'://'.$b['host'].(isset($b['port']) ? ':'.$b['port'] : '');
        if (str_starts_with($relative, '//')) {
            return $b['scheme'].':'.$relative;
        }
        if (str_starts_with($relative, '/')) {
            return $origin.$relative;
        }
        if (str_starts_with($relative, '?') || str_starts_with($relative, '#')) {
            return $origin.($b['path'] ?? '/').$relative;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
        $path = $dir.$relative;
        // Normalise ./ and ../ segments.
        $segments = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '..') {
                array_pop($segments);
            } elseif ($seg !== '.') {
                $segments[] = $seg;
            }
        }

        return $origin.'/'.ltrim(implode('/', $segments), '/');
    }
}
