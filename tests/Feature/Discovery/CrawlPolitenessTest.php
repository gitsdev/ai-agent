<?php

namespace Tests\Feature\Discovery;

use App\Services\Crawler\DomainThrottle;
use App\Services\Crawler\HttpTransport;
use App\Services\Crawler\RobotsService;
use App\Services\Crawler\ThrottledException;
use App\Services\Crawler\UrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class CrawlPolitenessTest extends TestCase
{
    use RefreshDatabase;

    private FakeTransport $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = new FakeTransport;
        $this->app->instance(HttpTransport::class, $this->fake);
        $this->app->instance(UrlGuard::class, new UrlGuard(fn () => ['93.184.216.34']));
    }

    public function test_robots_rules_are_obeyed_and_cached(): void
    {
        $this->fake->on('https://site.example.com/robots.txt', 200, "User-agent: *\nDisallow: /members\n");
        $robots = app(RobotsService::class);

        $this->assertTrue($robots->isAllowed('https://site.example.com/about'));
        $this->assertFalse($robots->isAllowed('https://site.example.com/members/list'));
        $this->assertCount(1, $this->fake->sent, 'robots.txt fetched once and cached');
    }

    public function test_missing_robots_allows_and_server_error_disallows(): void
    {
        $this->fake->on('https://a.example.com/robots.txt', 404)->on('https://b.example.com/robots.txt', 503);
        $robots = app(RobotsService::class);

        $this->assertTrue($robots->isAllowed('https://a.example.com/x'));
        $this->assertFalse($robots->isAllowed('https://b.example.com/x'));
    }

    public function test_throttle_allows_one_request_per_window(): void
    {
        $t = app(DomainThrottle::class);
        $t->acquire('site.example.com', 10);

        try {
            $t->acquire('site.example.com', 10);
            $this->fail('second request inside the window should be throttled');
        } catch (ThrottledException $e) {
            $this->assertTrue($e->retryAt->isFuture());
        }

        $t->acquire('other.example.com', 10); // other domains unaffected
        $this->travel(11)->seconds();
        $t->acquire('site.example.com', 10);
        $this->assertTrue(true);
    }

    public function test_daily_page_cap(): void
    {
        $t = app(DomainThrottle::class);
        $t->acquire('cap.example.com', 0, dailyCap: 2);
        $t->acquire('cap.example.com', 0, dailyCap: 2);
        $this->expectException(ThrottledException::class);
        $t->acquire('cap.example.com', 0, dailyCap: 2);
    }
}
