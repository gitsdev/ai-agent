<?php

namespace Tests\Feature\Enrichment;

use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Enums\EmailClassification;
use App\Enums\EnrichmentStatus;
use App\Enums\ExtractionMethod;
use App\Enums\PermissionStatus;
use App\Enums\Role;
use App\Livewire\Companies;
use App\Livewire\LeadLists;
use App\Models\Company;
use App\Models\ContactEmail;
use App\Models\DataProvenance;
use App\Models\DataSource;
use App\Models\User;
use App\Models\WebsiteEnrichment;
use App\Services\Crawler\HttpTransport;
use App\Services\Crawler\UrlGuard;
use App\Services\Enrichment\EnrichmentRunner;
use App\Services\Enrichment\MxChecker;
use App\Services\Leads\CompanyResolver;
use App\Services\Leads\ContactResolver;
use App\Services\Leads\LeadListService;
use App\Services\Leads\ProvenanceContext;
use App\Support\Deadline;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class WebsiteEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://acme-bistro.co.uk';   // websites are stored without www.

    private FakeTransport $fake;

    private bool $mx = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, ReferenceDataSeeder::class]);
        $this->fake = new FakeTransport;
        $this->app->instance(HttpTransport::class, $this->fake);
        $this->app->instance(UrlGuard::class, new UrlGuard(fn () => ['93.184.216.34']));
        $this->app->instance(MxChecker::class, new MxChecker(fn () => $this->mx));
    }

    private function company(array $attrs = []): Company
    {
        [$company] = app(CompanyResolver::class)->resolve($attrs + [
            'name' => 'Acme Bistro', 'website' => 'https://www.acme-bistro.co.uk/', 'country_code' => 'GB', 'city' => 'Leeds',
        ], new ProvenanceContext(ExtractionMethod::Manual, DataSource::system(DataSource::MANUAL_ENTRY)->id));

        return $company;
    }

    private function site(string $team = ''): void
    {
        $team = $team ?: <<<'HTML'
            <h1>Our Team</h1>
            <div><h3>Jane Doe</h3><p>Owner</p><a href="mailto:jane.doe@acme-bistro.co.uk">Email Jane</a></div>
            <div><h3>Raj Patel</h3><p>Operations Manager</p></div>
            <div><h3>Marco Rossi</h3><p>Head Chef</p></div>
            HTML;

        $this->fake
            ->on(self::SITE.'/robots.txt', 200, "User-agent: *\nDisallow: /private\n")
            ->on(self::SITE.'/', 200, <<<'HTML'
                <html><head><meta name="generator" content="WordPress 6.5"><meta name="viewport" content="width=device-width">
                <meta name="description" content="Family-run bistro in Leeds.">
                <script type="application/ld+json">{"@context":"https://schema.org","@type":"Restaurant","name":"Acme Bistro",
                  "telephone":"+44 113 496 0000","address":{"@type":"PostalAddress","streetAddress":"1 Park Row","postalCode":"LS1 5AB","addressLocality":"Leeds"}}</script>
                </head><body>
                <nav><a href="/our-team">Our team</a><a href="/private/staff">Staff area</a><a href="/impressum">Imprint</a><a href="/gallery.jpg">Gallery</a></nav>
                <a href="mailto:info@acme-bistro.co.uk">info@acme-bistro.co.uk</a>
                <a href="https://www.facebook.com/acmebistro">Facebook</a><a href="https://www.facebook.com/sharer/sharer.php?u=x">Share</a>
                <p>© 2019 Acme Bistro</p></body></html>
                HTML)
            ->on(self::SITE.'/our-team', 200, "<html><body>{$team}</body></html>")
            ->on(self::SITE.'/impressum', 200, '<html><body><p>Imprint</p><p>Managing Director: Tom Weber</p></body></html>');
    }

    /** Run ticks, moving the clock past the crawl delay between pages. */
    private function runToCompletion(Company $company, int $maxTicks = 10): WebsiteEnrichment
    {
        $runner = app(EnrichmentRunner::class);
        for ($i = 0; $i < $maxTicks; $i++) {
            $runner->tick(Deadline::seconds(30));
            $run = $company->latestEnrichment()->first();
            if (! $run->isActive()) {
                return $run;
            }
            $this->travel(11)->seconds();
        }
        $this->fail('analysis did not finish: '.json_encode($run->only(['status', 'queued_urls', 'last_error'])));
    }

    public function test_full_analysis_finds_people_emails_and_details(): void
    {
        $this->site();
        $company = $this->company();
        app(EnrichmentRunner::class)->queue($company);

        $run = $this->runToCompletion($company);
        $company->refresh();

        $this->assertSame(EnrichmentStatus::Done, $run->status);
        $this->assertSame(3, $run->pages_fetched, 'home, team and imprint; the robots-disallowed page is skipped');
        $this->assertContains('disallowed by robots.txt', array_column($run->visited_urls, 'note'));
        $this->assertNotContains(self::SITE.'/private/staff', $this->fake->urls());

        // People: decision-makers only, the owner first and primary.
        $contacts = $company->contacts()->get()->keyBy('full_name');
        $this->assertEqualsCanonicalizing(['Jane Doe', 'Raj Patel', 'Tom Weber'], $contacts->keys()->all());
        $jane = $contacts['Jane Doe'];
        $this->assertSame(ContactRole::Owner, $jane->contact_role);
        $this->assertSame(1, $jane->priority);
        $this->assertTrue($jane->is_primary);
        $this->assertFalse($contacts['Raj Patel']->is_primary);
        $this->assertTrue($company->owner_identified);
        $this->assertGreaterThan($contacts['Raj Patel']->relevance_score, $jane->relevance_score);

        // Published email assigned to the person it belongs to; shared inbox to the company.
        $this->assertSame(EmailClassification::Published, $jane->emails()->sole()->classification);
        $this->assertSame(ContactStatus::EmailFound, $jane->status);
        $this->assertSame('info@acme-bistro.co.uk', $company->general_email);

        // Pattern learned from Jane's address; others get INFERRED addresses (MX exists).
        $this->assertSame('first.last', $company->email_pattern);
        $this->assertSame('acme-bistro.co.uk', $company->email_domain);
        $this->assertTrue($company->mx_valid);
        $raj = $contacts['Raj Patel']->emails()->sole();
        $this->assertSame('raj.patel@acme-bistro.co.uk', $raj->email);
        $this->assertSame(EmailClassification::Inferred, $raj->classification);
        $this->assertSame('first.last', $raj->pattern_used);
        $this->assertSame(ContactStatus::Identified, $contacts['Raj Patel']->status, 'an inferred address is not "email found"');
        $this->assertSame('tom.weber@acme-bistro.co.uk', $contacts['Tom Weber']->emails()->sole()->email);
        $this->assertSame(0, ContactEmail::where('classification', 'verified')->count(), 'nothing is ever marked verified by analysis');
        $this->assertSame(ExtractionMethod::EmailPattern, DataProvenance::where('entity_type', $raj->getMorphClass())->where('entity_id', $raj->id)->value('extraction_method'));

        // Company details: blanks filled, with provenance.
        $this->assertSame('+441134960000', $company->phone_e164);
        $this->assertSame('1 Park Row', $company->address);
        $this->assertSame('Family-run bistro in Leeds.', $company->description);
        $this->assertSame(['https://www.facebook.com/acmebistro'], $company->social_links);
        $this->assertSame(['WordPress'], array_column($company->tech_indicators['technologies'], 'name'));
        $this->assertSame(2019, $company->tech_indicators['copyright_year']);
        $this->assertNotNull($company->last_enriched_at);
        $this->assertTrue(DataProvenance::where('entity_id', $company->id)->where('field', 'phone_e164')->where('source_url', self::SITE.'/')->exists());
        $this->assertSame(2, $run->summary['inferred_emails']);
    }

    public function test_no_inferred_emails_without_mx_records(): void
    {
        $this->mx = false;
        $this->site();
        $company = $this->company();
        app(EnrichmentRunner::class)->queue($company);
        $this->runToCompletion($company);

        $company->refresh();
        $this->assertSame('first.last', $company->email_pattern);
        $this->assertFalse($company->mx_valid);
        $this->assertSame(0, ContactEmail::where('classification', 'inferred')->count());
    }

    public function test_owner_not_identified_falls_back_to_next_priority(): void
    {
        $this->site('<div><h3>Raj Patel</h3><p>General Manager</p></div><div><h3>Ana Lima</h3><p>Operations Manager</p></div>');
        $this->fake->on(self::SITE.'/impressum', 404);
        $company = $this->company();
        app(EnrichmentRunner::class)->queue($company);
        $this->runToCompletion($company);

        $company->refresh();
        $this->assertFalse($company->owner_identified);
        $this->assertSame('Raj Patel', $company->contacts()->where('is_primary', true)->value('full_name'));
    }

    public function test_unreachable_or_off_domain_homepages_are_skipped(): void
    {
        $this->fake->on(self::SITE.'/robots.txt', 404)->on(self::SITE.'/', 404);
        $gone = $this->company();
        app(EnrichmentRunner::class)->queue($gone);
        $run = $this->runToCompletion($gone);
        $this->assertSame(EnrichmentStatus::Skipped, $run->status);
        $this->assertStringContainsString('HTTP 404', $run->last_error);
        $this->assertNotNull($gone->refresh()->last_enriched_at, 'not retried every tick');

        $this->fake->on('https://parked.example/robots.txt', 404)->on('https://parked.example/', 200, '<html><body>Domain for sale</body></html>')
            ->on('https://sold-bistro.co.uk/robots.txt', 404)
            ->on('https://sold-bistro.co.uk/', 301, '', ['location' => 'https://parked.example/']);
        $parked = $this->company(['name' => 'Sold Bistro', 'website' => 'https://www.sold-bistro.co.uk/']);
        app(EnrichmentRunner::class)->queue($parked);
        $run = $this->runToCompletion($parked);
        $this->assertSame(EnrichmentStatus::Skipped, $run->status);
        $this->assertStringContainsString('redirected to parked.example', $run->last_error);
        $this->assertSame(0, $parked->contacts()->count());
    }

    public function test_sites_that_only_answer_on_www_are_retried_there(): void
    {
        $this->site();
        $this->fake->routes[self::SITE.'/robots.txt'] = new \RuntimeException('HTTP request failed: Could not connect');
        $this->fake->routes[self::SITE.'/'] = new \RuntimeException('HTTP request failed: Could not connect');
        $this->fake->on('https://www.acme-bistro.co.uk/robots.txt', 404)
            ->on('https://www.acme-bistro.co.uk/', 200, '<html><body><a href="/our-team">Team</a></body></html>')
            ->on('https://www.acme-bistro.co.uk/our-team', 200, '<html><body><h3>Jane Doe</h3><p>Owner</p></body></html>');
        $company = $this->company();
        app(EnrichmentRunner::class)->queue($company);

        $run = $this->runToCompletion($company);

        $this->assertSame(EnrichmentStatus::Done, $run->status);
        $this->assertSame('https://www.acme-bistro.co.uk/', $run->visited_urls[0]['url']);
        $this->assertTrue($company->refresh()->owner_identified);
    }

    public function test_server_errors_are_retried_with_backoff(): void
    {
        $this->fake->on(self::SITE.'/robots.txt', 404)->on(self::SITE.'/', 503);
        $company = $this->company();
        $run = app(EnrichmentRunner::class)->queue($company);

        app(EnrichmentRunner::class)->tick(Deadline::seconds(30));

        $run->refresh();
        $this->assertSame(EnrichmentStatus::Queued, $run->status);
        $this->assertSame(1, $run->attempts);
        $this->assertTrue($run->available_at->greaterThan(now()->addMinute()));
    }

    public function test_disabling_the_source_stops_website_analysis(): void
    {
        DataSource::system(DataSource::COMPANY_WEBSITES)->update(['is_enabled' => false]);
        $company = $this->company();
        app(EnrichmentRunner::class)->queue($company);

        $run = $this->runToCompletion($company);

        $this->assertSame(EnrichmentStatus::Skipped, $run->status);
        $this->assertCount(0, $this->fake->sent);
    }

    public function test_queue_rules(): void
    {
        $runner = app(EnrichmentRunner::class);
        $company = $this->company();

        $first = $runner->queue($company);
        $this->assertTrue($first->is($runner->queue($company)), 'one pending run per company');

        $first->update(['status' => EnrichmentStatus::Done]);
        $company->update(['last_enriched_at' => now()->subDays(5)]);
        $this->assertNull($runner->queue($company), 'analysed recently');
        $this->assertNotNull($runner->queue($company, force: true));

        $this->assertNull($runner->queue($this->company(['name' => 'No Site Cafe', 'website' => null])));
    }

    public function test_discovered_companies_with_a_website_are_queued(): void
    {
        DataSource::where('adapter', 'overpass')->update(['permission_status' => PermissionStatus::Approved->value, 'is_enabled' => true]);
        $this->fake->handle('https://overpass-api.de/api/interpreter', fn () => FakeTransport::jsonResponse(['elements' => [
            ['type' => 'node', 'id' => 1, 'tags' => ['amenity' => 'restaurant', 'name' => 'Site Cafe', 'website' => 'https://sitecafe.co.uk']],
            ['type' => 'node', 'id' => 2, 'tags' => ['amenity' => 'restaurant', 'name' => 'Stall Without Site']],
        ]]));
        $list = app(LeadListService::class)->create(['name' => 'L'], [
            'country_code' => 'GB', 'city' => 'Leeds', 'target_roles' => ['owner'],
            'business_category_id' => \App\Models\BusinessCategory::where('name', 'Restaurants')->value('id'),
        ], User::factory()->create()->id);
        app(\App\Services\Discovery\DiscoveryOrchestrator::class)->start($list);
        app(\App\Services\Discovery\DiscoveryRunner::class)->tick(Deadline::seconds(30));

        $this->assertSame(['Site Cafe'], WebsiteEnrichment::with('company')->get()->pluck('company.name')->all());
        $this->assertFalse(Company::where('name', 'Stall Without Site')->value('owner_identified'));
    }

    public function test_manual_contacts_are_ranked_immediately(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $company = $this->company();
        app(ContactResolver::class)->resolve($company, ['full_name' => 'Gina Ops', 'job_title' => 'Operations Manager'],
            new ProvenanceContext(ExtractionMethod::Manual));

        Livewire::actingAs($admin)->test(Companies\Show::class, ['company' => $company])
            ->set('contact.full_name', 'Olu Owner')->set('contact.job_title', 'Co-owner')
            ->call('addContact')
            ->assertSee('Primary contact');

        $this->assertTrue($company->refresh()->owner_identified);

        $this->assertSame('Olu Owner', $company->contacts()->where('is_primary', true)->value('full_name'));
    }

    public function test_company_page_runs_an_analysis_and_lead_list_queues_in_bulk(): void
    {
        $this->site();
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $company = $this->company();

        Livewire::actingAs($admin)->test(Companies\Show::class, ['company' => $company])
            ->assertSee('Not analysed yet')
            ->call('analyseWebsite')
            ->assertSet('analysing', true)
            ->assertSee('1 page(s) read');

        $this->travel(11)->seconds();
        $component = Livewire::actingAs($admin)->test(Companies\Show::class, ['company' => $company])->set('analysing', true);
        for ($i = 0; $i < 4; $i++) {
            $component->call('continueAnalysis');
            $this->travel(11)->seconds();
        }
        $component->assertSet('analysing', false)->assertSee('Primary contact')->assertSee('first.last@acme-bistro.co.uk')->assertSee('WordPress');

        $list = app(LeadListService::class)->create(['name' => 'Bulk'], ['country_code' => 'GB', 'target_roles' => ['owner']], $admin->id);
        app(LeadListService::class)->addCompanies($list, [$company->id], $admin->id);
        Livewire::actingAs($admin)->test(LeadLists\Show::class, ['leadList' => $list])
            ->set('selected', [$company->id])
            ->call('bulk', 'analyse');
        $this->assertSame(EnrichmentStatus::Queued, $company->latestEnrichment()->first()->status);

        $this->artisan('guild:enrichment-tick', ['--seconds' => 25])->expectsOutputToContain('Ran 1 step(s)')->assertSuccessful();
    }
}
