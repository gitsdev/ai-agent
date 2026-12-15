<?php

namespace App\Services\Crawler;

/** Performs one HTTP exchange to a pre-vetted IP. Redirects are NOT followed here. */
interface HttpTransport
{
    /**
     * @param  array{url: string, host: string, port: int, ip: string}  $target
     * @param  array<string, string>  $headers
     */
    public function send(string $method, array $target, array $headers, ?string $body, int $maxBytes, int $connectTimeout, int $timeout): HttpResponse;
}
