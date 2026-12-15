<?php

namespace Tests\Unit;

use App\Services\Crawler\RobotsTxt;
use PHPUnit\Framework\TestCase;

class RobotsTxtTest extends TestCase
{
    public function test_rules_longest_match_and_agents(): void
    {
        $r = new RobotsTxt("User-agent: *\nDisallow: /private\nAllow: /private/public\nDisallow: /*.pdf$\nCrawl-delay: 5\n\nUser-agent: GuildLeadBot\nDisallow: /no-guild\n");

        $this->assertTrue($r->isAllowed('SomeBot/1.0', '/'));
        $this->assertFalse($r->isAllowed('SomeBot/1.0', '/private/x'));
        $this->assertTrue($r->isAllowed('SomeBot/1.0', '/private/public/page'));
        $this->assertFalse($r->isAllowed('SomeBot/1.0', '/files/a.pdf'));
        $this->assertTrue($r->isAllowed('SomeBot/1.0', '/files/a.pdf?x'));
        $this->assertSame(5.0, $r->crawlDelay('SomeBot'));

        // A specific group replaces the * group for that agent.
        $this->assertFalse($r->isAllowed('GuildLeadBot/1.0 (+https://x)', '/no-guild'));
        $this->assertTrue($r->isAllowed('GuildLeadBot/1.0', '/private/x'));
    }

    public function test_disallow_all_and_empty(): void
    {
        $this->assertFalse((new RobotsTxt("User-agent: *\nDisallow: /"))->isAllowed('X', '/anything'));
        $this->assertTrue((new RobotsTxt("User-agent: *\nDisallow:"))->isAllowed('X', '/anything'));
        $this->assertTrue((new RobotsTxt(''))->isAllowed('X', '/'));
    }
}
