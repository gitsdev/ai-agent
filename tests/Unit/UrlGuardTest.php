<?php

namespace Tests\Unit;

use App\Services\Crawler\BlockedUrlException;
use App\Services\Crawler\UrlGuard;
use Tests\TestCase;

class UrlGuardTest extends TestCase
{
    private function guard(array $dns = []): UrlGuard
    {
        return new UrlGuard(fn (string $host) => $dns[$host] ?? ['93.184.216.34']);
    }

    public static function blockedUrls(): array
    {
        return [
            'loopback' => ['http://127.0.0.1/'],
            'loopback alt' => ['http://127.1.2.3/admin'],
            'private 10/8' => ['http://10.0.0.5/'],
            'private 172.16/12' => ['http://172.20.1.1/'],
            'private 192.168' => ['http://192.168.1.1/'],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'],
            'cgnat' => ['http://100.64.0.1/'],
            'zero' => ['http://0.0.0.0/'],
            'ipv6 loopback' => ['http://[::1]/'],
            'ipv6 unique local' => ['http://[fd00::1]/'],
            'ipv6 link local' => ['http://[fe80::1]/'],
            'ipv4-mapped ipv6' => ['http://[::ffff:127.0.0.1]/'],
            'localhost' => ['http://localhost/'],
            'dot-local' => ['http://printer.local/'],
            'single label' => ['http://intranet/'],
            'file scheme' => ['file:///etc/passwd'],
            'gopher' => ['gopher://example.com/'],
            'ftp' => ['ftp://example.com/'],
            'credentials' => ['http://user:pass@example.com/'],
            'non-standard port' => ['http://example.com:8080/'],
            'redis port' => ['http://example.com:6379/'],
            'linkedin' => ['https://www.linkedin.com/in/someone'],
            'google maps' => ['https://maps.google.com/?q=x'],
        ];
    }

    /** @dataProvider blockedUrls */
    public function test_blocks_unsafe_urls(string $url): void
    {
        $this->expectException(BlockedUrlException::class);
        $this->guard()->check($url);
    }

    public function test_blocks_hostnames_that_resolve_to_private_addresses(): void
    {
        $this->expectException(BlockedUrlException::class);
        $this->guard(['evil.example.com' => ['93.184.216.34', '10.0.0.1']])->check('https://evil.example.com/');
    }

    public function test_blocks_unresolvable_hosts(): void
    {
        $this->expectException(BlockedUrlException::class);
        $this->guard(['nowhere.example' => []])->check('https://nowhere.example/');
    }

    public function test_allows_public_hosts_and_returns_pinned_ip(): void
    {
        $t = $this->guard(['shop.example.com' => ['93.184.216.34']])->check('https://shop.example.com/menu');
        $this->assertSame('93.184.216.34', $t['ip']);
        $this->assertSame(443, $t['port']);
        $this->assertSame('shop.example.com', $t['host']);
    }

    public function test_public_ip_classification(): void
    {
        $g = $this->guard();
        $this->assertTrue($g->isPublicIp('8.8.8.8'));
        $this->assertTrue($g->isPublicIp('2606:4700:4700::1111'));
        $this->assertFalse($g->isPublicIp('172.31.255.255'));
        $this->assertTrue($g->isPublicIp('172.32.0.1'));
        $this->assertFalse($g->isPublicIp('not-an-ip'));
    }
}
