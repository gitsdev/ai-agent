<?php

namespace Tests\Feature\Discovery;

use App\Enums\DiscoveryJobStatus;
use App\Enums\ExtractionMethod;
use App\Enums\LeadListStatus;
use App\Enums\PermissionStatus;
use App\Enums\Role;
use App\Livewire\Companies;
use App\Livewire\LeadLists;
use App\Livewire\Sources;
use App\Models\BusinessCategory;
use App\Models\Company;
use App\Models\CompanyDuplicateCandidate;
use App\Models\DataSource;
use App\Models\LeadList;
use App\Models\User;
use App\Services\Crawler\HttpTransport;
use App\Services\Crawler\UrlGuard;
use App\Services\Leads\CompanyResolver;
use App\Services\Leads\ContactResolver;
use App\Services\Leads\LeadListService;
use App\Services\Leads\ProvenanceContext;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\FakeTransport;
use Tests\TestCase;

class DuplicatesAndDiscoveryScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $researcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, ReferenceDataSeeder::class]);
        $this->admin = User::factory()->create()->assignRole(Role::Admin->value);
        $this->researcher = User::factory()->create()->assignRole(Role::Researcher->value);
    }

    private function ctx(): ProvenanceContext
    {
        return new ProvenanceContext(ExtractionMethod::Manual, DataSource::system(DataSource::MANUAL_ENTRY)->id);
    }

    /** @return array{0: Company, 1: Company} */
    private function similarPair(): array
    {
        $resolver = app(CompanyResolver::class);
        [$a] = $resolver->resolve(['name' => 'Golden Dragon Restaurant', 'country_code' => 'SG', 'city' => 'Singapore', 'website' => 'https://goldendragon.com.sg'], $this->ctx());
        [$b] = $resolver->resolve(['name' => 'Golden Dragon Restaurants', 'country_code' => 'SG', 'city' => 'Singapore', 'phone' => '+65 6111 2222'], $this->ctx());

        return [$a, $b];
    }

    public function test_similar_names_in_the_same_city_are_flagged_not_merged(): void
    {
        [$a, $b] = $this->similarPair();

        $this->assertFalse($a->is($b));
        $candidate = CompanyDuplicateCandidate::firstOrFail();
        $this->assertSame([$b->id, $a->id], [$candidate->company_id, $candidate->duplicate_of_id]);
        $this->assertGreaterThanOrEqual(88, $candidate->similarity);

        // The same name in a different city is not flagged.
        $resolver = app(CompanyResolver::class);
        $resolver->resolve(['name' => 'Golden Dragon Restaurant', 'country_code' => 'SG', 'city' => 'Jurong'], $this->ctx());
        $this->assertSame(1, CompanyDuplicateCandidate::count());
    }

    public function test_merge_moves_contacts_lists_and_fills_blanks(): void
    {
        [$keep, $dup] = $this->similarPair();
        app(ContactResolver::class)->resolve($dup, ['full_name' => 'Mei Tan', 'job_title' => 'Owner'], $this->ctx());
        $svc = app(LeadListService::class);
        $list = $svc->create(['name' => 'SG'], ['country_code' => 'SG', 'target_roles' => ['owner']], $this->admin->id);
        $svc->addCompanies($list, [$dup->id], $this->admin->id);
        $candidate = CompanyDuplicateCandidate::firstOrFail();

        Livewire::actingAs($this->admin)->test(Companies\Show::class, ['company' => $keep])
            ->assertSee('Possible duplicate')
            ->call('mergeDuplicate', $candidate->id, 'this')
            ->assertHasNoErrors();

        $keep->refresh();
        $this->assertNull(Company::find($dup->id));
        $this->assertSame('+6561112222', $keep->phone_e164, 'blank phone filled from the merged record');
        $this->assertSame(['Mei Tan'], $keep->contacts()->pluck('full_name')->all());
        $this->assertTrue($list->companies()->whereKey($keep->id)->exists());
        $this->assertSame(0, CompanyDuplicateCandidate::count());
    }

    public function test_dismissed_duplicates_disappear_from_the_company_page(): void
    {
        [$keep] = $this->similarPair();
        $candidate = CompanyDuplicateCandidate::firstOrFail();

        Livewire::actingAs($this->researcher)->test(Companies\Show::class, ['company' => $keep])
            ->call('dismissDuplicate', $candidate->id)
            ->assertDontSee('Possible duplicate');
        $this->assertSame('dismissed', $candidate->refresh()->status);
        $this->assertSame(2, Company::count());
    }

    public function test_discovery_panel_starts_and_runs_a_batch(): void
    {
        $fake = (new FakeTransport)->handle('https://overpass-api.de/api/interpreter', fn () => FakeTransport::jsonResponse(['elements' => [
            ['type' => 'node', 'id' => 7, 'tags' => ['amenity' => 'restaurant', 'name' => 'Panel Test Kitchen', 'website' => 'https://paneltest.com.sg']],
        ]]));
        $this->app->instance(HttpTransport::class, $fake);
        $this->app->instance(UrlGuard::class, new UrlGuard(fn () => ['93.184.216.34']));
        DataSource::where('adapter', 'overpass')->update(['permission_status' => PermissionStatus::Approved->value, 'is_enabled' => true]);

        $svc = app(LeadListService::class);
        $list = $svc->create(['name' => 'Panel list'], [
            'country_code' => 'SG', 'city' => 'Bedok', 'target_roles' => ['owner'],
            'business_category_id' => BusinessCategory::where('name', 'Restaurants')->value('id'),
        ], $this->researcher->id);
        $list->update(['status' => LeadListStatus::Active]);

        Livewire::actingAs($this->researcher)->test(LeadLists\DiscoveryPanel::class, ['leadList' => $list])
            ->assertSee('Start discovery')
            ->call('start')
            ->assertSee('Discovery started with 1 task(s).')
            ->call('runBatch')
            ->assertSee('Last batch: 1 task(s), 1 candidate(s)')
            ->assertSee('Panel Test Kitchen')
            ->assertSee('OpenStreetMap');

        $this->assertSame(DiscoveryJobStatus::Completed, $list->latestDiscoveryJob()->first()->status);
        $this->actingAs($this->researcher)->get("/lead-lists/{$list->id}")->assertOk()->assertSee('Automated discovery');
    }

    public function test_lead_list_form_saves_source_urls_and_rejects_linkedin(): void
    {
        $list = LeadList::factory()->create();
        $list->criteria()->create(['country_code' => 'GB', 'target_roles' => ['owner']]);

        Livewire::actingAs($this->admin)->test(LeadLists\Edit::class, ['leadList' => $list])
            ->set('form.source_urls', "https://www.linkedin.com/company/acme")
            ->call('save')
            ->assertHasErrors('form.source_urls')
            ->set('form.source_urls', "https://assoc.example.org/members\n\nhttps://assoc.example.org/members\nhttps://other.example.org/list")
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['https://assoc.example.org/members', 'https://other.example.org/list'], $list->criteria->refresh()->source_urls);
    }

    public function test_source_registry_saves_adapter_config_and_requires_reapproval(): void
    {
        $source = DataSource::create([
            'name' => 'Restaurant Association', 'domain' => 'assoc.example.org', 'type' => 'directory',
            'terms_url' => 'https://assoc.example.org/terms', 'permission_status' => PermissionStatus::Approved, 'is_enabled' => true,
            'robots_status' => 'allowed', 'crawl_delay_seconds' => 10, 'max_pages_per_day' => 100,
        ]);

        Livewire::actingAs($this->admin)->test(Sources\Index::class)
            ->call('edit', $source->id)
            ->set('form.adapter', 'directory')
            ->set('form.config', '{not json')
            ->call('save')
            ->assertHasErrors('form.config')
            ->set('form.config', '{"start_urls": ["https://assoc.example.org/members?city={city}"]}')
            ->call('save')
            ->assertHasNoErrors();

        $source->refresh();
        $this->assertSame('directory', $source->adapter);
        $this->assertSame(['start_urls' => ['https://assoc.example.org/members?city={city}']], $source->config);
        $this->assertSame(PermissionStatus::Pending, $source->permission_status);
        $this->assertFalse($source->is_enabled);
    }
}
