<?php

namespace Tests\Support;

use App\Services\Crawler\HttpResponse;
use App\Services\Crawler\HttpTransport;
use RuntimeException;

/** Scripted HTTP responses keyed by URL (exact match, or prefix ending in '*'). */
class FakeTransport implements HttpTransport
{
    /** @var array<string, HttpResponse|callable|\Throwable> */
    public array $routes = [];

    /** @var list<array{method: string, url: string, ip: string, body: ?string}> */
    public array $sent = [];

    public function on(string $url, int $status = 200, string $body = '', array $headers = []): static
    {
        $this->routes[$url] = new HttpResponse($status, array_change_key_case($headers + ['content-type' => 'text/html'], CASE_LOWER), $body, $url);

        return $this;
    }

    public function json(string $url, array $data, int $status = 200): static
    {
        return $this->on($url, $status, json_encode($data), ['content-type' => 'application/json']);
    }

    public function send(string $method, array $target, array $headers, ?string $body, int $maxBytes, int $connectTimeout, int $timeout): HttpResponse
    {
        $this->sent[] = ['method' => $method, 'url' => $target['url'], 'ip' => $target['ip'], 'body' => $body];
        $route = $this->routes[$target['url']] ?? null;
        if (! $route) {
            foreach ($this->routes as $pattern => $r) {
                if (str_ends_with($pattern, '*') && str_starts_with($target['url'], rtrim($pattern, '*'))) {
                    $route = $r;
                    break;
                }
            }
        }
        if ($route instanceof \Throwable) {
            throw $route;
        }
        if ($route instanceof \Closure) {
            $route = $route($method, $target['url'], $body);
        }
        if ($route === null) {
            return new HttpResponse(404, [], '', $target['url']);
        }
        if (strlen($route->body) > $maxBytes) {
            return new HttpResponse($route->status, $route->headers, substr($route->body, 0, $maxBytes), $target['url'], true);
        }

        return new HttpResponse($route->status, $route->headers, $route->body, $target['url']);
    }

    /** Respond dynamically: fn (string $method, string $url, ?string $body): HttpResponse */
    public function handle(string $url, \Closure $handler): static
    {
        $this->routes[$url] = $handler;

        return $this;
    }

    public static function jsonResponse(array $data, int $status = 200): HttpResponse
    {
        return new HttpResponse($status, ['content-type' => 'application/json'], json_encode($data), '');
    }

    public function urls(): array
    {
        return array_column($this->sent, 'url');
    }
}
