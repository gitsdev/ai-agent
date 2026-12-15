<?php

namespace Tests\Unit;

use App\Services\Crawler\BlockedUrlException;
use App\Services\Crawler\SafeHttpClient;
use App\Services\Crawler\UrlGuard;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class SafeHttpClientTest extends TestCase
{
    private FakeTransport $fake;

    private SafeHttpClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = new FakeTransport;
        $dns = ['good.example.com' => ['93.184.216.34'], 'other.example.com' => ['93.184.216.35'], 'rebind.example.com' => ['192.168.0.10']];
        $this->client = new SafeHttpClient(new UrlGuard(fn ($h) => $dns[$h] ?? []), $this->fake);
    }

    public function test_follows_safe_redirects_and_pins_ip(): void
    {
        $this->fake->on('https://good.example.com/', 301, '', ['location' => '/home'])
            ->on('https://good.example.com/home', 302, '', ['location' => 'https://other.example.com/x'])
            ->on('https://other.example.com/x', 200, 'hello');

        $res = $this->client->get('https://good.example.com/');

        $this->assertSame('hello', $res->body);
        $this->assertSame('https://other.example.com/x', $res->url);
        $this->assertSame('93.184.216.35', $this->fake->sent[2]['ip']);
    }

    public function test_redirect_to_private_address_is_blocked(): void
    {
        $this->fake->on('https://good.example.com/', 302, '', ['location' => 'http://169.254.169.254/latest/meta-data/']);
        $this->expectException(BlockedUrlException::class);
        $this->client->get('https://good.example.com/');
    }

    public function test_redirect_to_host_resolving_privately_is_blocked(): void
    {
        $this->fake->on('https://good.example.com/', 302, '', ['location' => 'https://rebind.example.com/']);
        $this->expectException(BlockedUrlException::class);
        $this->client->get('https://good.example.com/');
    }

    public function test_redirect_limit(): void
    {
        $this->fake->on('https://good.example.com/a', 302, '', ['location' => '/b'])
            ->on('https://good.example.com/b', 302, '', ['location' => '/c'])
            ->on('https://good.example.com/c', 302, '', ['location' => '/d'])
            ->on('https://good.example.com/d', 302, '', ['location' => '/e']);
        $this->expectException(BlockedUrlException::class);
        $this->client->get('https://good.example.com/a');
    }

    public function test_sends_identifying_user_agent_and_caps_body(): void
    {
        config(['guild.crawler.max_body_bytes' => 10]);
        $this->fake->on('https://good.example.com/big', 200, str_repeat('x', 50));
        $res = $this->client->get('https://good.example.com/big');
        $this->assertTrue($res->truncated);
        $this->assertSame(10, strlen($res->body));
    }

    public function test_resolve_url(): void
    {
        $this->assertSame('https://a.com/x/z', SafeHttpClient::resolveUrl('https://a.com/x/y', 'z'));
        $this->assertSame('https://a.com/z', SafeHttpClient::resolveUrl('https://a.com/x/y', '../z'));
        $this->assertSame('https://b.com/', SafeHttpClient::resolveUrl('https://a.com/x', '//b.com/'));
        $this->assertSame('https://a.com/p?q=1', SafeHttpClient::resolveUrl('https://a.com/p', '?q=1'));
    }
}
