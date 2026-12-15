<?php

namespace Tests\Feature\Discovery;

use App\Enums\DiscoveryJobStatus;
use App\Enums\DiscoveryTaskStatus;
use App\Enums\LeadListStatus;
use App\Enums\PermissionStatus;
use App\Models\BusinessCategory;
use App\Models\Company;
use App\Models\DataSource;
use App\Models\DataProvenance;
use App\Models\DiscoveryJob;
use App\Models\DiscoveryTask;
use App\Models\LeadList;
use App\Models\User;
use App\Services\Crawler\HttpResponse;
use App\Services\Crawler\HttpTransport;
use App\Services\Crawler\UrlGuard;
use App\Services\Discovery\DiscoveryOrchestrator;
use App\Services\Discovery\DiscoveryRunner;
use App\Services\Leads\LeadListService;
use App\Support\Deadline;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class DiscoveryEngineTest extends TestCase
{
    use RefreshDatabase;

    private const OVERPASS = 'https://overpass-api.de/api/interpreter';

    private FakeTransport $fake;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        $this->fake = new FakeTransport;
        $this->app->instance(HttpTransport::class, $this->fake);
        $this->app->instance(UrlGuard::class, new UrlGuard(fn () => ['93.184.216.34']));
        $this->user = User::factory()->create();
    }

    private function enable(string $adapter): DataSource
    {
        $source = DataSource::where('adapter', $adapter)->firstOrFail();
        $source->update(['permission_status' => PermissionStatus::Approved, 'is_enabled' => true]);

        return $source;
    }

    private function makeList(array $criteria = [], array $list = []): LeadList
    {
        return app(LeadListService::class)->create($list + ['name' => 'Test list'], $criteria + [
            'country_code' => 'SG',
            'business_category_id' => BusinessCategory::where('name', 'Restaurants')->value('id'),
            'target_roles' => ['owner', 'founder'],
            'website_requirement' => 'prefer_with',
            'email_requirement' => 'prefer_published',
        ], $this->user->id);
    }

    private function osmNode(int $id, string $name, array $tags = []): array
    {
        return ['type' => 'node', 'id' => $id, 'lat' => 1.3, 'lon' => 103.8, 'tags' => ['amenity' => 'restaurant', 'name' => $name] + $tags];
    }

    private function tick(?int $jobId = null): array
    {
        return app(DiscoveryRunner::class)->tick(Deadline::seconds(30), $jobId);
    }

    public function test_overpass_city_query_creates_companies_with_provenance_and_list_membership(): void
    {
        $this->enable('overpass');
        $this->fake->handle(self::OVERPASS, function ($method, $url, $body) {
            $ql = urldecode((string) $body);
            $this->assertSame('POST', $method);
            $this->assertStringContainsString('"name"="Tanjong Pagar"', $ql);
            $this->assertStringContainsString('["amenity"="restaurant"]', $ql);

            return FakeTransport::jsonResponse(['elements' => [
                $this->osmNode(1, 'Lau Pa Sat Grill', ['website' => 'https://laupasatgrill.com.sg', 'phone' => '+65 6123 4567', 'email' => 'hello@laupasatgrill.com.sg']),
                $this->osmNode(2, 'Corner Noodle House', ['addr:street' => 'Tras Street', 'addr:housenumber' => '12']),
                ['type' => 'node', 'id' => 3, 'tags' => ['amenity' => 'restaurant']], // no name: ignored
            ]]);
        });

        $list = $this->makeList(['city' => 'Tanjong Pagar']);
        $job = app(DiscoveryOrchestrator::class)->start($list, $this->user->id);
        $this->assertSame(1, $job->total_tasks);

        $stats = $this->tick();

        $this->assertSame(['tasks' => 1, 'candidates' => 2], $stats);
        $job->refresh();
        $this->assertSame(DiscoveryJobStatus::Completed, $job->status);
        $this->assertSame(2, $job->companies_created);
        $this->assertSame(100, $job->progressPercent());

        $grill = Company::where('primary_domain', 'laupasatgrill.com.sg')->firstOrFail();
        $this->assertSame('+6561234567', $grill->phone_e164);
        $this->assertSame('Tanjong Pagar', $grill->city);
        $this->assertTrue($grill->emails()->where('email', 'hello@laupasatgrill.com.sg')->where('classification', 'published')->exists());
        $this->assertTrue($list->companies()->whereKey($grill->id)->exists());
        $this->assertSame('discovery', $list->companies()->whereKey($grill->id)->first()->pivot->added_via);

        $prov = DataProvenance::where('entity_type', $grill->getMorphClass())->where('entity_id', $grill->id)->first();
        $this->assertNotNull($prov);
        $this->assertSame('https://www.openstreetmap.org/node/1', $prov->source_url);
        $this->assertSame(2, $job->results()->where('outcome', 'created')->count());
    }

    public function test_country_wide_overpass_splits_into_admin_areas_and_rediscovery_matches_existing(): void
    {
        $this->enable('overpass');
        $calls = 0;
        $this->fake->handle(self::OVERPASS, function ($m, $u, $body) use (&$calls) {
            $calls++;
            $ql = urldecode((string) $body);
            if (str_contains($ql, 'out tags;')) {
                return FakeTransport::jsonResponse(['elements' => [
                    ['type' => 'relation', 'id' => 100, 'tags' => ['name' => 'Central Region']],
                    ['type' => 'relation', 'id' => 200, 'tags' => ['name' => 'East Region']],
                ]]);
            }
            $this->assertMatchesRegularExpression('/area\(id:3600000[12]00\)/', $ql);

            return FakeTransport::jsonResponse(['elements' => [$this->osmNode(str_contains($ql, '3600000100') ? 10 : 20, 'Same Place Cafe', ['website' => 'https://sameplace.com.sg'])]]);
        });

        $list = $this->makeList();
        $job = app(DiscoveryOrchestrator::class)->start($list);
        $this->tick();                                // areas task; the follow-ups wait for the crawl delay
        $this->assertSame(3, $job->refresh()->total_tasks);

        $this->travel(11)->seconds();
        $this->tick();
        $this->travel(11)->seconds();
        $this->tick();

        $job->refresh();
        $this->assertSame(3, $calls);
        $this->assertSame(DiscoveryJobStatus::Completed, $job->status);
        $this->assertSame(1, $job->companies_created);
        $this->assertSame(1, $job->companies_matched, 'the same domain found in a second area is matched, not duplicated');
        $this->assertSame(1, Company::count());
    }

    public function test_crawl_delay_requeues_without_spending_an_attempt(): void
    {
        $this->enable('overpass');
        $this->fake->handle(self::OVERPASS, fn () => FakeTransport::jsonResponse(['elements' => []]));
        $a = app(DiscoveryOrchestrator::class)->start($this->makeList(['city' => 'Bedok'], ['name' => 'A']));
        $b = app(DiscoveryOrchestrator::class)->start($this->makeList(['city' => 'Jurong'], ['name' => 'B']));

        $this->tick();

        $this->assertSame(DiscoveryJobStatus::Completed, $a->refresh()->status);
        $waiting = $b->tasks()->first();
        $this->assertSame(DiscoveryTaskStatus::Queued, $waiting->status);
        $this->assertSame(0, $waiting->attempts);
        $this->assertTrue($waiting->available_at->isFuture());
        $this->assertCount(1, $this->fake->sent);
    }

    public function test_server_errors_retry_with_backoff_then_fail_the_task(): void
    {
        $this->enable('overpass');
        $this->fake->on(self::OVERPASS, 503);
        $job = app(DiscoveryOrchestrator::class)->start($this->makeList(['city' => 'Bedok']));

        $this->tick();
        $task = $job->tasks()->first();
        $this->assertSame(DiscoveryTaskStatus::Queued, $task->status);
        $this->assertSame(1, $task->attempts);
        $this->assertStringContainsString('503', $task->last_error);
        $this->assertTrue($task->available_at->greaterThan(now()->addMinute()));

        $this->travel(3)->minutes();
        $this->tick();
        $this->travel(5)->minutes();
        $this->tick();

        $task->refresh();
        $job->refresh();
        $this->assertSame(DiscoveryTaskStatus::Failed, $task->status);
        $this->assertSame(3, $task->attempts);
        $this->assertSame(1, $job->failed_tasks);
        $this->assertSame(DiscoveryJobStatus::Completed, $job->status);
        $this->assertCount(3, $this->fake->sent);
    }

    public function test_discovery_limit_stops_the_job(): void
    {
        $this->enable('overpass');
        $this->fake->handle(self::OVERPASS, fn () => FakeTransport::jsonResponse(['elements' => array_map(
            fn ($i) => $this->osmNode($i, "Limit Test Diner {$i}", ['website' => "https://diner{$i}.com.sg"]), range(1, 5))]));

        $job = app(DiscoveryOrchestrator::class)->start($this->makeList(['city' => 'Bedok'], ['discovery_limit' => 3]));
        $this->tick();

        $job->refresh();
        $this->assertSame(3, $job->companies_created);
        $this->assertSame(DiscoveryJobStatus::Completed, $job->status);
        $this->assertSame(3, $job->leadList->companies()->count());
    }

    public function test_list_requirements_filter_candidates(): void
    {
        $this->enable('overpass');
        $this->fake->handle(self::OVERPASS, fn () => FakeTransport::jsonResponse(['elements' => [
            $this->osmNode(1, 'Has Website Bistro', ['website' => 'https://bistro.com.sg']),
            $this->osmNode(2, 'No Website Stall'),
        ]]));

        $job = app(DiscoveryOrchestrator::class)->start($this->makeList(['city' => 'Bedok', 'website_requirement' => 'with']));
        $this->tick();

        $this->assertSame(1, $job->refresh()->companies_created);
        $this->assertSame(1, $job->companies_skipped);
        $this->assertSame('No website (list requires one)', $job->results()->where('outcome', 'skipped')->value('message'));
        $this->assertFalse(Company::where('name', 'No Website Stall')->exists());
    }

    public function test_pausing_the_list_pauses_discovery_and_restarting_resumes_it(): void
    {
        $this->enable('overpass');
        $this->fake->handle(self::OVERPASS, fn () => FakeTransport::jsonResponse(['elements' => []]));
        $svc = app(LeadListService::class);
        $list = $this->makeList(['city' => 'Bedok']);
        $this->actingAs($this->user);

        $svc->transition($list, LeadListStatus::Active);
        $job = $list->latestDiscoveryJob()->firstOrFail();
        $this->assertSame(DiscoveryJobStatus::Running, $job->status);

        $svc->transition($list, LeadListStatus::Paused);
        $this->assertSame(DiscoveryJobStatus::Paused, $job->refresh()->status);
        $this->assertSame(['tasks' => 0, 'candidates' => 0], $this->tick(), 'paused jobs are not processed');

        $svc->transition($list, LeadListStatus::Active);
        $this->assertSame(DiscoveryJobStatus::Running, $job->refresh()->status);
        $this->assertSame(1, DiscoveryJob::count(), 'restart resumes the same job');
        $this->tick();
        $this->assertSame(DiscoveryJobStatus::Completed, $job->refresh()->status);
    }

    public function test_unapproved_sources_are_never_used(): void
    {
        $this->fake->handle(self::OVERPASS, fn () => $this->fail('a pending source must not be called'));
        $job = app(DiscoveryOrchestrator::class)->start($this->makeList(['city' => 'Bedok']));

        $this->assertSame(0, $job->total_tasks);
        $this->assertSame(DiscoveryJobStatus::Completed, $job->status);
        $this->assertNotNull($job->last_error);
    }

    public function test_source_disabled_mid_job_skips_its_tasks(): void
    {
        $source = $this->enable('overpass');
        $job = app(DiscoveryOrchestrator::class)->start($this->makeList(['city' => 'Bedok']));
        $source->update(['is_enabled' => false]);

        $this->tick();

        $this->assertSame(DiscoveryTaskStatus::Skipped, $job->tasks()->first()->status);
        $this->assertSame(DiscoveryJobStatus::Completed, $job->refresh()->status);
        $this->assertCount(0, $this->fake->sent);
    }

    public function test_expired_leases_are_recovered_and_eventually_fail(): void
    {
        $this->enable('overpass');
        $job = app(DiscoveryOrchestrator::class)->start($this->makeList(['city' => 'Bedok']));
        $runner = app(DiscoveryRunner::class);

        $task = $runner->claimNext();
        $this->assertSame(DiscoveryTaskStatus::Running, $task->status);
        $this->assertNull($runner->claimNext(), 'a leased task cannot be claimed twice');

        $this->travel(2)->minutes();          // worker died; lease expired
        $this->assertSame(1, $runner->recoverExpiredLeases());
        $this->assertSame(DiscoveryTaskStatus::Queued, $task->refresh()->status);

        $runner->claimNext();
        $this->travel(2)->minutes();
        $runner->recoverExpiredLeases();
        $runner->claimNext();
        $this->travel(2)->minutes();
        $runner->recoverExpiredLeases();

        $this->assertSame(DiscoveryTaskStatus::Failed, $task->refresh()->status);
        $this->assertSame(1, $job->refresh()->failed_tasks);
        $this->assertSame(DiscoveryJobStatus::Completed, $job->status);
    }

    public function test_user_urls_are_crawled_politely(): void
    {
        $this->fake
            ->on('https://assoc.example.org/robots.txt', 200, "User-agent: *\nDisallow: /private\n")
            ->on('https://assoc.example.org/members', 200, <<<'HTML'
                <html><head><script type="application/ld+json">
                {"@context":"https://schema.org","@graph":[
                  {"@type":"Restaurant","name":"Member One Kitchen","url":"https://memberone.com.sg","telephone":"+65 6000 1111","email":"info@memberone.com.sg"},
                  {"@type":"Restaurant","name":"Member Two Eatery","url":"https://membertwo.com.sg"}
                ]}</script></head><body></body></html>
                HTML);

        $list = $this->makeList(['source_urls' => ['https://assoc.example.org/members', 'https://assoc.example.org/private/list']]);
        $job = app(DiscoveryOrchestrator::class)->start($list);
        $this->assertSame(2, $job->total_tasks);

        $this->tick();
        $this->travel(11)->seconds();
        $this->tick();

        $job->refresh();
        $this->assertSame(2, $job->companies_created);
        $this->assertSame(DiscoveryJobStatus::Completed, $job->status);
        $this->assertStringContainsString('robots.txt', $job->tasks()->where('status', 'skipped')->value('last_error'));
        $this->assertNotContains('https://assoc.example.org/private/list', $this->fake->urls());
        $this->assertTrue(Company::where('primary_domain', 'memberone.com.sg')->firstOrFail()->emails()->exists());
    }

    public function test_companies_house_finds_companies_directors_and_owners(): void
    {
        config(['guild.sources.companies_house_api_key' => 'test-key']);
        $this->enable('companies_house');
        $base = 'https://api.company-information.service.gov.uk';
        $this->fake
            ->json("{$base}/advanced-search/companies*", ['hits' => 1, 'items' => [[
                'company_name' => 'ACME DIGITAL LTD', 'company_number' => '01234567', 'company_status' => 'active',
                'registered_office_address' => ['address_line_1' => '1 High Street', 'locality' => 'LEEDS', 'postal_code' => 'LS1 1AA'],
                'sic_codes' => ['73110'],
            ]]])
            ->json("{$base}/company/01234567/officers*", ['items' => [
                ['name' => 'SMITH, Jane Mary', 'officer_role' => 'director', 'occupation' => 'company director'],
                ['name' => 'OLD, Former', 'officer_role' => 'director', 'resigned_on' => '2020-01-01'],
            ]])
            ->json("{$base}/company/01234567/persons-with-significant-control", ['items' => [
                ['kind' => 'individual-person-with-significant-control', 'name_elements' => ['forename' => 'Raj', 'surname' => 'Patel'],
                    'natures_of_control' => ['ownership-of-shares-75-to-100-percent']],
            ]]);

        $list = $this->makeList([
            'country_code' => 'GB', 'city' => 'Leeds',
            'business_category_id' => BusinessCategory::whereNotNull('sic_codes')->where('name', 'like', '%Agenc%')->value('id'),
        ]);
        $job = app(DiscoveryOrchestrator::class)->start($list);
        for ($i = 0; $i < 3; $i++) {
            $this->tick();
            $this->travel(2)->seconds();
        }

        $job->refresh();
        $this->assertSame(DiscoveryJobStatus::Completed, $job->status, json_encode($job->tasks()->get(['type', 'status', 'last_error'])));
        $company = Company::where('name', 'Acme Digital Ltd')->firstOrFail();
        $this->assertSame(1, Company::count(), 'officer and PSC tasks match the same company');
        $this->assertSame('Leeds', $company->city);
        $this->assertSame(['Jane Mary Smith', 'Raj Patel'], $company->contacts()->pluck('full_name')->sort()->values()->all());
        $this->assertSame('owner', $company->contacts()->where('full_name', 'Raj Patel')->first()->contact_role->value);
        $this->assertSame(2, $job->contacts_created);
    }

    public function test_discovery_tick_command_runs(): void
    {
        $this->enable('overpass');
        $this->fake->handle(self::OVERPASS, fn () => FakeTransport::jsonResponse(['elements' => [$this->osmNode(1, 'Cron Cafe')]]));
        app(DiscoveryOrchestrator::class)->start($this->makeList(['city' => 'Bedok']));

        $this->artisan('guild:discovery-tick', ['--seconds' => 25])->expectsOutputToContain('Processed 1 task(s)')->assertSuccessful();
        $this->artisan('guild:recovery-tick')->expectsOutputToContain('Recovered 0')->assertSuccessful();
        $this->assertTrue(Company::where('name', 'Cron Cafe')->exists());
    }
}
