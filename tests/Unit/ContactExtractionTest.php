<?php

namespace Tests\Unit;

use App\Enums\ContactRole;
use App\Services\Crawler\HtmlExtractor;
use App\Services\Enrichment\EmailPatternService;
use App\Services\Enrichment\PageFinder;
use App\Services\Enrichment\RulePersonExtractor;
use App\Services\Enrichment\TechFingerprinter;
use App\Services\Leads\Normalizer;
use Tests\TestCase;

class ContactExtractionTest extends TestCase
{
    private function people(string $body, string $head = ''): array
    {
        $html = new HtmlExtractor("<html><head>{$head}</head><body>{$body}</body></html>", 'https://acme.co.uk/team');
        $found = (new RulePersonExtractor)->extract($html, 'https://acme.co.uk/team');

        return collect($found)->mapWithKeys(fn ($p) => [$p['full_name'] => $p['job_title']])->all();
    }

    public function test_team_cards_with_decision_maker_titles(): void
    {
        $people = $this->people(<<<'HTML'
            <h2>Meet the Team</h2>
            <div class="card"><h3>Jane Doe</h3><p>Owner</p></div>
            <div class="card"><h3>Raj Patel</h3><p>General Manager</p></div>
            <div class="card"><h3>Marco Rossi</h3><p>Head Chef</p></div>
            <blockquote>"Lovely food!" <cite>Sarah Jones</cite></blockquote>
            HTML);

        $this->assertSame(['Jane Doe' => 'Owner', 'Raj Patel' => 'General Manager'], $people);
    }

    public function test_sentence_patterns_and_other_languages(): void
    {
        $this->assertSame(['Jane Doe' => 'Owner'], $this->people('<p>Meet Jane Doe, owner of the bistro since 2010.</p>'));
        $this->assertSame(['Max Mustermann' => 'Inhaber'], $this->people('<p>Impressum</p><p>Inhaber: Max Mustermann</p>'));
        $this->assertSame(['Anna Smith' => 'Founder', 'Tom Smith' => 'Founder'], $this->people('<p>The cafe was founded in 1998 by Anna Smith and Tom Smith.</p>'));
    }

    public function test_json_ld_founder_and_person(): void
    {
        $people = $this->people('', '<script type="application/ld+json">'.json_encode([
            '@context' => 'https://schema.org', '@type' => 'Restaurant', 'name' => 'Acme',
            'founder' => ['@type' => 'Person', 'name' => 'Lucy Grey'],
            'employee' => [['@type' => 'Person', 'name' => 'Ben Ode', 'jobTitle' => 'CTO']],
        ]).'</script>');

        $this->assertSame(['Lucy Grey' => 'Founder', 'Ben Ode' => 'CTO'], $people);
    }

    public function test_titles_map_to_roles_in_several_languages(): void
    {
        $this->assertSame(ContactRole::Owner, ContactRole::fromTitle('Propriétaire'));
        $this->assertSame(ContactRole::Executive, ContactRole::fromTitle('Geschäftsführerin'));
        $this->assertSame(ContactRole::Founder, ContactRole::fromTitle('Co-Founder & CEO'));
        $this->assertSame(ContactRole::Operations, ContactRole::fromTitle('Director of Operations'));
        $this->assertSame(ContactRole::Other, ContactRole::fromTitle('Head Chef'));
        $this->assertSame(1, ContactRole::Owner->priority());
    }

    public function test_email_patterns(): void
    {
        $svc = new EmailPatternService;

        $this->assertSame('first.last', $svc->patternFor('jane.doe@acme.co.uk', 'Jane Doe'));
        $this->assertSame('flast', $svc->patternFor('jdoe@acme.co.uk', 'Jane Doe'));
        $this->assertSame('first', $svc->patternFor('jane@acme.co.uk', 'Jane Doe'));
        $this->assertSame('first.last', $svc->patternFor('jose.nunez@acme.es', 'José Núñez'), 'accents are transliterated');
        $this->assertNull($svc->patternFor('info@acme.co.uk', 'Jane Doe'));
        $this->assertTrue($svc->isRoleInbox('Reservations@acme.co.uk'));
        $this->assertFalse($svc->isRoleInbox('jane@acme.co.uk'));

        $learned = $svc->learn([
            ['email' => 'jane.doe@acme.co.uk', 'name' => 'Jane Doe'],
            ['email' => 'raj.patel@acme.co.uk', 'name' => 'Raj Patel'],
            ['email' => 'info@acme.co.uk', 'name' => 'Raj Patel'],
            ['email' => 'tom@acme.co.uk', 'name' => 'Tom Smith'],
        ]);
        $this->assertSame(['pattern' => 'first.last', 'domain' => 'acme.co.uk', 'examples' => 2], $learned);
        $this->assertSame('ben.ode', $svc->build('first.last', 'Ben Ode'));
        $this->assertSame('bode', $svc->build('flast', 'Ben Ode'));
        $this->assertNull($svc->build('first.last', 'Madonna'), 'cannot infer without a last name');
        $this->assertNull($svc->learn([['email' => 'hello@acme.co.uk', 'name' => 'Jane Doe']]));
    }

    public function test_page_finder_prefers_team_and_contact_pages_on_the_same_domain(): void
    {
        $html = new HtmlExtractor(<<<'HTML'
            <a href="/">Home</a><a href="/menu">Menu</a><a href="/our-team">Our team</a><a href="/about-us#story">About</a>
            <a href="/kontakt">Kontakt</a><a href="/impressum">Impressum</a><a href="/brochure.pdf">About (PDF)</a>
            <a href="https://facebook.com/acme">About on Facebook</a><a href="https://careers.acme.co.uk/jobs">Jobs</a>
            <a href="/blog">Blog</a><a href="/blog/post-1">Blog</a>
            HTML, 'https://www.acme.co.uk/');

        $pages = (new PageFinder(app(Normalizer::class)))->find($html->links(), 'acme.co.uk', 7, ['https://www.acme.co.uk/']);

        $this->assertSame([
            'https://www.acme.co.uk/our-team',
            'https://www.acme.co.uk/about-us',
            'https://www.acme.co.uk/kontakt',
            'https://www.acme.co.uk/impressum',
            'https://www.acme.co.uk/menu',
            'https://careers.acme.co.uk/jobs',   // subdomains of the same business count
            'https://www.acme.co.uk/blog',
        ], $pages);
        $this->assertNotContains('https://www.acme.co.uk/brochure.pdf', $pages);
    }

    public function test_tech_fingerprint_and_protected_emails(): void
    {
        $html = new HtmlExtractor(<<<'HTML'
            <html><head><meta name="generator" content="WordPress 6.4"><script src="https://www.opentable.com/widget/reservation/loader"></script></head>
            <body><a href="/cdn-cgi/l/email-protection#2a43444c456a4b49474f04494547">[email protected]</a><p>© 2016 Acme</p></body></html>
            HTML, 'http://acme.com/');

        $tech = (new TechFingerprinter)->analyze($html, 'http://acme.com/');

        $this->assertSame(['WordPress', 'OpenTable'], array_column($tech['technologies'], 'name'));
        $this->assertFalse($tech['https']);
        $this->assertFalse($tech['mobile_viewport']);
        $this->assertSame(2016, $tech['copyright_year']);
        $this->assertSame(['info@acme.com'], $html->protectedEmails());
    }
}
