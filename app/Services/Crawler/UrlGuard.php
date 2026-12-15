<?php

namespace App\Services\Crawler;

use Closure;

/**
 * SSRF protection (PRD §17). A URL is allowed only if:
 *  - scheme is http/https, no credentials, default ports only;
 *  - the host is not blocked by policy (LinkedIn, Google Maps);
 *  - every address the host resolves to is public (private, loopback, link-local,
 *    metadata, CGNAT, multicast, reserved and IPv4-mapped IPv6 ranges are refused).
 * The vetted IP is returned so the HTTP client can pin it (defeats DNS rebinding).
 */
class UrlGuard
{
    /** IPv4 CIDR ranges that must never be fetched. */
    private const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
    ];

    /** IPv6 prefixes that must never be fetched. */
    private const BLOCKED_V6 = [
        '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16',
        'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /** @var Closure(string): list<string> */
    private Closure $resolver;

    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::systemResolver(...);
    }

    /**
     * @return array{url: string, host: string, port: int, ip: string}
     *
     * @throws BlockedUrlException
     */
    public function check(string $url): array
    {
        $parts = parse_url(trim($url));
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new BlockedUrlException('Malformed URL.');
        }
        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new BlockedUrlException("Scheme [{$scheme}] is not allowed.");
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new BlockedUrlException('URLs with credentials are not allowed.');
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (! in_array($port, [80, 443], true)) {
            throw new BlockedUrlException("Port {$port} is not allowed.");
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        $host = trim($host, '[]');
        if (function_exists('idn_to_ascii') && ! filter_var($host, FILTER_VALIDATE_IP)) {
            $host = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host;
        }
        $this->assertHostAllowed($host);

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')
                || str_ends_with($host, '.internal') || ! str_contains($host, '.')) {
                throw new BlockedUrlException('Internal host names are not allowed.');
            }
            $ips = ($this->resolver)($host);
            if (! $ips) {
                throw new BlockedUrlException("Host [{$host}] does not resolve.");
            }
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                throw new BlockedUrlException("Host [{$host}] resolves to a non-public address.");
            }
        }

        return ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            foreach (self::BLOCKED_V4 as $cidr) {
                if ($this->inCidr($ip, $cidr)) {
                    return false;
                }
            }

            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            foreach (self::BLOCKED_V6 as $cidr) {
                if ($this->inCidr($ip, $cidr)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    private function assertHostAllowed(string $host): void
    {
        foreach ((array) config('guild.crawler.blocked_domains', []) as $blocked) {
            if ($host === $blocked || str_ends_with($host, '.'.$blocked)) {
                throw new BlockedUrlException("Automated access to [{$blocked}] is not permitted.");
            }
        }
    }

    private function inCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr);
        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }

    /** @return list<string> */
    private static function systemResolver(string $host): array
    {
        $ips = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type) ?: [];
            foreach ($records as $r) {
                if (! empty($r['ip'])) {
                    $ips[] = $r['ip'];
                }
                if (! empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if (! $ips) {
            $v4 = @gethostbynamel($host) ?: [];
            $ips = $v4;
        }

        return array_values(array_unique($ips));
    }
}
