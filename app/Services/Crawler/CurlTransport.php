<?php

namespace App\Services\Crawler;

use RuntimeException;

class CurlTransport implements HttpTransport
{
    public function send(string $method, array $target, array $headers, ?string $body, int $maxBytes, int $connectTimeout, int $timeout): HttpResponse
    {
        $ch = curl_init($target['url']);
        $buffer = '';
        $truncated = false;
        $responseHeaders = [];

        $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = "{$k}: {$v}";
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,                    // redirects are re-validated by SafeHttpClient
            CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"], // pin the vetted IP
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_ENCODING => '',                             // accept gzip/deflate
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$responseHeaders) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($k))] = trim($v);
                } elseif (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = []; // new response block
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$buffer, &$truncated, $maxBytes) {
                $room = $maxBytes - strlen($buffer);
                if ($room <= 0) {
                    $truncated = true;

                    return 0; // abort transfer
                }
                $buffer .= substr($chunk, 0, $room);
                if (strlen($chunk) > $room) {
                    $truncated = true;

                    return 0;
                }

                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($ok === false && ! ($truncated && $errno === CURLE_WRITE_ERROR)) {
            throw new RuntimeException("HTTP request failed: {$error}");
        }

        return new HttpResponse($status, $responseHeaders, $buffer, $target['url'], $truncated);
    }
}
