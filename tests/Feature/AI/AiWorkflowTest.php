<?php

namespace Tests\Feature\AI;

use App\Enums\AiTaskStatus;
use App\Enums\AiTaskType;
use App\Enums\ContactRole;
use App\Enums\EnrichmentStatus;
use App\Enums\ExtractionMethod;
use App\Enums\Role;
use App\Livewire\Ai;
use App\Livewire\Companies;
use App\Livewire\LeadLists;
use App\Models\AiTask;
use App\Models\AiTaskSetting;
use App\Models\Company;
use App\Models\CompanyInsight;
use App\Models\Contact;
use App\Models\DataProvenance;
use App\Models\DataSource;
use App\Models\LeadList;
use App\Models\LeadScore;
use App\Models\User;
use App\Models\WebsiteEnrichment;
use App\Services\AI\AIBudgetService;
use App\Services\AI\AiWorkflow;
use App\Services\AI\LeadScoringService;
use App\Services\AI\Providers\ClaudeClient;
use App\Services\Leads\CompanyResolver;
use App\Services\Leads\LeadListService;
use App\Services\Leads\ProvenanceContext;
use App\Support\Deadline;
use App\Support\Settings;
use Database\Seeders\AiSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\FakeClaude;
use Tests\TestCase;

class AiWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://acme-bistro.co.uk';

    private FakeClaude $claude;

    /** Sub-scores Gemini returns for lead scoring. */
    private array $geminiScores = ['service_relevance' => 90, 'software_requirements' => 80, 'growth_indicators' => 70, 'digital_maturity' => 85];

    private string|array|null $geminiOverride = null;

    private ?int $geminiStatus = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['guild.ai.gemini.api_key' => 'test-key', 'guild.ai.claude.daily_budget_usd' => 0.10]);
        $this->seed([RolesAndPermissionsSeeder::class, ReferenceDataSeeder::class, AiSeeder::class]);
        $this->claude = new FakeClaude;
        $this->app->instance(ClaudeClient::class, $this->claude);
        Http::fake(fn (Request $r) => $this->geminiReply($r));
    }

    /** Answers by the schema requested, like the real structured-output API. */
    private function geminiReply(Request $r)
    {
        if ($this->geminiStatus) {
            return Http::response(['error' => ['message' => 'overloaded']], $this->geminiStatus);
        }
        $props = array_keys($r['generationConfig']['responseJsonSchema']['properties'] ?? []);
        $data = match (true) {
            $this->geminiOverride !== null => $this->geminiOverride,
            in_array('business_model', $props, true) => $this->summary(),
            in_array('scores', $props, true) => $this->qualification($this->geminiScores),
            in_array('roles', $props, true) => ['roles' => [['title' => 'Directeur général', 'role' => 'executive'], ['title' => 'Chef de cuisine', 'role' => 'other']]],
            default => [],
        };

        return Http::response([
            'candidates' => [['content' => ['parts' => [['text' => is_string($data) ? $data : json_encode($data)]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1200, 'candidatesTokenCount' => 300],
        ]);
    }

    private function summary(): array
    {
        return [
            'summary' => 'Family-run bistro in Leeds with two sites.',
            'business_model' => 'Restaurant', 'services' => ['Dine-in', 'Takeaway'], 'target_customers' => 'Local diners',
            'digital_presence' => 'Basic WordPress site, no online ordering', 'size_estimate' => 'small', 'locations_count' => 2,
            'software_needs' => ['Online ordering'], 'opportunities' => [['opportunity' => 'Add online ordering', 'guild_service' => 'Restaurant software']],
            'facts' => [['statement' => 'Two locations', 'source_url' => self::SITE.'/about']], 'assumptions' => [],
        ];
    }

    private function qualification(array $scores): array
    {
        return [
            'scores' => $scores, 'suitability' => 'high',
            'requirements' => ['Online ordering'], 'challenges' => ['Phone-only bookings'],
            'recommended_service' => 'Restaurant & hospitality software', 'reasoning' => 'Growing bistro without online ordering.',
            'outreach_angle' => 'Take bookings online',
            'facts' => [
                ['statement' => 'Bookings by phone only', 'source_url' => 'https://www.acme-bistro.co.uk/contact/'],   // same page, other form
                ['statement' => 'Opening a third site', 'source_url' => 'https://news.example.com/acme'],          // not a page we sent
            ],
            'assumptions' => ['Likely 10-20 staff'],
        ];
    }

    private function company(array $attrs = []): Company
    {
        [$company] = app(CompanyResolver::class)->resolve($attrs + [
            'name' => 'Acme Bistro', 'website' => self::SITE, 'country_code' => 'GB', 'city' => 'Leeds',
        ], new ProvenanceContext(ExtractionMethod::Manual, DataSource::system(DataSource::MANUAL_ENTRY)->id));

        return $company;
    }

    private function enriched(Company $company): WebsiteEnrichment
    {
        return WebsiteEnrichment::create([
            'company_id' => $company->id, 'status' => EnrichmentStatus::Done, 'finished_at' => now(),
            'findings' => ['pages' => [self::SITE.'/' => 'Welcome to Acme Bistro.', self::SITE.'/contact' => 'Call us to book a table.']],
        ]);
    }

    private function tick(): array
    {
        return app(AiWorkflow::class)->tick(Deadline::seconds(200));
    }

    // ------------------------------------------------------------ pipeline

    public function test_full_pipeline_from_website_analysis_to_claude_qualification(): void
    {
        $this->geminiScores = ['service_relevance' => 100, 'software_requirements' => 95, 'growth_indicators' => 90, 'digital_maturity' => 95];
        $company = $this->company();
        $this->enriched($company);

        app(AiWorkflow::class)->afterEnrichment($company);
        $this->assertSame(AiTaskType::WebsiteSummary, AiTask::sole()->task_type);

        $this->claude->queue = [$this->qualification(['service_relevance' => 95, 'software_requirements' => 90, 'growth_indicators' => 80, 'digital_maturity' => 90])];
        $stats = $this->tick();

        $this->assertSame(3, $stats['done']);   // summary → scoring → detailed qualification
        $company->refresh();

        // Website analysis stored, blank fields filled and recorded as AI inferences.
        $this->assertSame(1, CompanyInsight::count());
        $this->assertSame('small', $company->size_estimate);
        $this->assertSame(2, $company->locations_count);
        $this->assertTrue(DataProvenance::where('entity_id', $company->id)->where('field', 'size_estimate')
            ->where('extraction_method', ExtractionMethod::AiGemini->value)->where('is_ai_inference', true)->exists());

        // Two scores; only the Claude one is current.
        $this->assertSame(2, LeadScore::where('company_id', $company->id)->count());
        $current = LeadScore::where('is_current', true)->sole();
        $this->assertSame('claude', $current->provider);
        $this->assertSame('complex_qualification', $current->task_type);
        $this->assertSame($current->total, $company->opportunity_score);
        $this->assertCount(1, $this->claude->sent);
        $this->assertGreaterThan(0, app(AIBudgetService::class)->row()->spent_usd);

        // Facts must cite a page we provided; the rest become assumptions.
        $this->assertSame(['Bookings by phone only'], array_column($current->facts, 'statement'));
        $this->assertContains('Opening a third site', $current->assumptions);
        $this->assertContains('Likely 10-20 staff', $current->assumptions);
    }

    public function test_total_is_weighted_in_php_with_computed_criteria(): void
    {
        $company = $this->company();
        $this->enriched($company);
        app(AiWorkflow::class)->queue($company, AiTaskType::LeadScoring);
        AiTaskSetting::for(AiTaskType::ComplexQualification)->update(['escalate_at_score' => null]);   // no escalation here

        $this->tick();

        $score = LeadScore::sole();
        $c = $score->criteria;
        $this->assertSame(90, $c['service_relevance']);
        $this->assertSame(0, $c['decision_maker_availability']);   // no contacts
        $this->assertGreaterThan(0, $c['data_reliability']);
        $w = config('guild.scoring.weights');
        $expected = (int) round(array_sum(array_map(fn ($k) => $w[$k] * $c[$k], array_keys($w))) / array_sum($w));
        $this->assertSame($expected, $score->total);
        $this->assertSame(0, AiTask::where('task_type', AiTaskType::ComplexQualification->value)->count());
    }

    public function test_out_of_range_scores_are_clamped(): void
    {
        $this->geminiScores = ['service_relevance' => 140, 'software_requirements' => -5, 'growth_indicators' => 50, 'digital_maturity' => 50];
        $company = $this->company(['website' => null, 'name' => 'No Site Cafe']);
        app(AiWorkflow::class)->queue($company, AiTaskType::LeadScoring);

        $this->tick();

        $c = LeadScore::sole()->criteria;
        $this->assertSame([100, 0], [$c['service_relevance'], $c['software_requirements']]);
    }

    public function test_weight_changes_rescore_without_ai_calls(): void
    {
        $company = $this->company();
        app(AiWorkflow::class)->queue($company, AiTaskType::LeadScoring);
        AiTaskSetting::for(AiTaskType::ComplexQualification)->update(['escalate_at_score' => null]);
        $this->tick();
        Http::assertSentCount(1);

        Settings::set('scoring.weights', ['service_relevance' => 100, 'software_requirements' => 0, 'growth_indicators' => 0,
            'digital_maturity' => 0, 'decision_maker_availability' => 0, 'data_reliability' => 0]);
        $this->assertSame(1, app(LeadScoringService::class)->rescoreAll());

        $this->assertSame(90, LeadScore::sole()->total);
        $this->assertSame(90, $company->fresh()->opportunity_score);
        Http::assertSentCount(1);
    }

    public function test_exhausted_budget_without_fallback_waits_for_the_rollover(): void
    {
        AiTaskSetting::for(AiTaskType::ComplexQualification)->update(['allow_gemini_fallback' => false]);
        app(AIBudgetService::class)->row()->update(['spent_usd' => 0.10]);
        $company = $this->company();
        $task = app(AiWorkflow::class)->queue($company, AiTaskType::ComplexQualification, ['force_claude' => true]);

        $this->tick();

        $task->refresh();
        $this->assertSame(AiTaskStatus::AwaitingBudget, $task->status);
        $this->assertTrue($task->available_at->gt(now()));
        $this->assertSame([], $this->claude->sent);

        // Next UTC day: rollover makes it due again and it runs on Claude.
        $this->travelTo(now('UTC')->addDay()->startOfDay()->addMinutes(5));
        $this->artisan('guild:budget-rollover')->assertSuccessful();
        $this->claude->queue = [$this->qualification($this->geminiScores)];
        $this->tick();

        $this->assertSame(AiTaskStatus::Done, $task->fresh()->status);
        $this->assertSame('claude', LeadScore::where('is_current', true)->sole()->provider);
    }

    public function test_unusable_output_is_sent_for_review(): void
    {
        $this->geminiOverride = 'not json at all';
        $company = $this->company();
        $task = app(AiWorkflow::class)->queue($company, AiTaskType::LeadScoring);

        $this->tick();

        $this->assertSame(AiTaskStatus::NeedsReview, $task->fresh()->status);
        $this->assertSame(0, LeadScore::count());
    }

    public function test_provider_errors_are_retried_with_backoff(): void
    {
        $this->geminiStatus = 503;
        $task = app(AiWorkflow::class)->queue($this->company(), AiTaskType::LeadScoring);

        $this->tick();

        $task->refresh();
        $this->assertSame(AiTaskStatus::Queued, $task->status);
        $this->assertTrue($task->available_at->gt(now()->addMinute()));
        $this->assertStringContainsString('overloaded', $task->last_error);
    }

    public function test_contact_roles_are_classified_by_ai(): void
    {
        $company = $this->company();
        $dg = Contact::create(['company_id' => $company->id, 'full_name' => 'Anne Martin', 'normalized_name' => 'anne martin', 'job_title' => 'Directeur général', 'contact_role' => ContactRole::Other]);
        $chef = Contact::create(['company_id' => $company->id, 'full_name' => 'Paul Leroy', 'normalized_name' => 'paul leroy', 'job_title' => 'Chef de cuisine', 'contact_role' => ContactRole::Other]);
        app(AiWorkflow::class)->queue($company, AiTaskType::ContactRoleClassification);

        $this->tick();

        $this->assertSame(ContactRole::Executive, $dg->fresh()->contact_role);
        $this->assertSame(ContactRole::Other, $chef->fresh()->contact_role);
        $this->assertTrue($dg->fresh()->is_primary);
    }

    public function test_one_pending_task_per_company_and_type(): void
    {
        $company = $this->company();
        $a = app(AiWorkflow::class)->queue($company, AiTaskType::LeadScoring);
        $b = app(AiWorkflow::class)->queue($company, AiTaskType::LeadScoring);

        $this->assertTrue($a->is($b));
        $this->assertSame(1, AiTask::count());
    }

    public function test_expired_leases_are_recovered(): void
    {
        $task = app(AiWorkflow::class)->queue($this->company(), AiTaskType::LeadScoring);
        $task->forceFill(['status' => AiTaskStatus::Running, 'locked_until' => now()->subMinute(), 'attempts' => 1])->save();

        $this->artisan('guild:recovery-tick')->assertSuccessful();

        $this->assertSame(AiTaskStatus::Queued, $task->fresh()->status);
    }

    public function test_no_auto_queueing_without_a_configured_provider(): void
    {
        config(['guild.ai.gemini.api_key' => null]);
        $this->claude->enabled = false;
        $this->geminiScores = ['service_relevance' => 100, 'software_requirements' => 95, 'growth_indicators' => 90, 'digital_maturity' => 95];
        $company = $this->company();
        $this->enriched($company);

        app(AiWorkflow::class)->afterEnrichment($company);

        $this->assertSame(0, AiTask::count());
    }

    // ------------------------------------------------------------ screens

    public function test_company_page_qualifies_and_shows_facts_and_assumptions(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $company = $this->company();
        $this->enriched($company);
        AiTaskSetting::for(AiTaskType::ComplexQualification)->update(['escalate_at_score' => null]);

        $component = Livewire::actingAs($admin)->test(Companies\Show::class, ['company' => $company])
            ->call('qualify')
            ->assertSet('qualifying', true);     // summary ran; scoring is still due
        $component->call('continueQualification')->assertSet('qualifying', false)
            ->assertSee('Bookings by phone only')
            ->assertSee('AI assumptions (not verified)')
            ->assertSee('Opening a third site')
            ->assertSee('Add online ordering');
    }

    public function test_lead_list_bulk_qualify_and_score_column(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $list = LeadList::factory()->create();
        $company = $this->company();
        app(LeadListService::class)->addCompanies($list, [$company->id], $admin->id);
        $company->forceFill(['opportunity_score' => 82])->save();

        Livewire::actingAs($admin)->test(LeadLists\Show::class, ['leadList' => $list])
            ->assertSee('82')
            ->set('selected', [$company->id])
            ->call('bulk', 'qualify');

        $this->assertSame(1, AiTask::where('company_id', $company->id)->count());
    }

    public function test_ai_screens_and_permissions(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);
        $manager = User::factory()->create()->assignRole(Role::Manager->value);
        $researcher = User::factory()->create()->assignRole(Role::Researcher->value);

        $this->actingAs($admin)->get('/ai')->assertOk()->assertSee('Claude budget today');
        $this->actingAs($admin)->get('/ai/settings')->assertOk()->assertSee('Task routing');
        $this->actingAs($manager)->get('/ai')->assertOk();
        $this->actingAs($manager)->get('/ai/settings')->assertForbidden();
        $this->actingAs($researcher)->get('/ai')->assertForbidden();
    }

    public function test_settings_validate_weights_and_audit_the_budget(): void
    {
        $admin = User::factory()->create()->assignRole(Role::Admin->value);

        Livewire::actingAs($admin)->test(Ai\Settings::class)
            ->set('weights.service_relevance', '50')
            ->call('saveWeights')
            ->assertHasErrors('weights')
            ->set('weights.service_relevance', '30')
            ->call('saveWeights')
            ->assertHasNoErrors()
            ->set('dailyLimit', '0.25')
            ->call('saveBudget')
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta(0.25, app(AIBudgetService::class)->dailyLimit(), 1e-9);
        $this->assertDatabaseHas('activity_logs', ['action' => 'ai.budget.limit_changed', 'user_id' => $admin->id]);
    }
}
