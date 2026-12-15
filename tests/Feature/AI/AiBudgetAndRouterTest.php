<?php

namespace Tests\Feature\AI;

use App\Enums\AiProvider;
use App\Enums\AiTaskType;
use App\Models\AiBudgetReservation;
use App\Models\AiDailyBudget;
use App\Models\AiProviderConfig;
use App\Models\AiTaskSetting;
use App\Models\AiUsageLog;
use App\Services\AI\AIBudgetService;
use App\Services\AI\AIProviderRouter;
use App\Services\AI\AiProviderException;
use App\Services\AI\AiRequest;
use App\Services\AI\AiUnavailableException;
use App\Services\AI\AwaitingBudgetException;
use App\Services\AI\Providers\ClaudeClient;
use App\Services\AI\SchemaValidator;
use Database\Seeders\AiSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeClaude;
use Tests\TestCase;

class AiBudgetAndRouterTest extends TestCase
{
    use RefreshDatabase;

    private FakeClaude $claude;

    protected function setUp(): void
    {
        parent::setUp();
        config(['guild.ai.gemini.api_key' => 'test-key', 'guild.ai.claude.daily_budget_usd' => 0.10]);
        $this->seed([RolesAndPermissionsSeeder::class, AiSeeder::class]);
        $this->claude = new FakeClaude;
        $this->app->instance(ClaudeClient::class, $this->claude);
    }

    private function budget(): AIBudgetService
    {
        return app(AIBudgetService::class);
    }

    private function request(AiTaskType $type = AiTaskType::ComplexQualification): AiRequest
    {
        return new AiRequest($type, 'system', 'user', [
            'type' => 'object',
            'properties' => ['answer' => ['type' => 'string'], 'n' => ['type' => 'integer']],
            'required' => ['answer', 'n'],
        ], 't-1');
    }

    private function gemini(array|string $data, array $extra = []): void
    {
        $text = is_string($data) ? $data : json_encode($data);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP'] + $extra],
            'usageMetadata' => ['promptTokenCount' => 800, 'candidatesTokenCount' => 200, 'thoughtsTokenCount' => 50],
        ])]);
    }

    // ------------------------------------------------------------ budget

    public function test_prd_example_rejects_a_request_that_does_not_fit_the_remaining_budget(): void
    {
        $this->budget()->row()->update(['spent_usd' => 0.065]);

        $this->assertNull($this->budget()->reserve('complex_qualification', 'm', 0.045));   // only $0.035 left
        $this->assertNotNull($ok = $this->budget()->reserve('complex_qualification', 'm', 0.030));

        $row = $this->budget()->row();
        $this->assertEqualsWithDelta(0.030, $row->reserved_usd, 1e-9);
        $this->assertSame(AiBudgetReservation::RESERVED, $ok->status);
        $this->assertDatabaseHas('activity_logs', ['action' => 'ai.budget.rejected']);
    }

    public function test_commit_release_and_expiry_keep_the_ledger_consistent(): void
    {
        $b = $this->budget();
        $a = $b->reserve('t', 'm', 0.020);
        $c = $b->reserve('t', 'm', 0.020);
        $d = $b->reserve('t', 'm', 0.020);

        $b->commit($a, 0.004);                 // actual cost below the estimate
        $b->release($c);                       // never reached the provider
        $d->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(1, $b->expireStale());   // may have been billed: counts at the estimate
        $b->commit($d->fresh(), 0.001);        // late settlement is ignored

        $row = $b->row();
        $this->assertEqualsWithDelta(0, $row->reserved_usd, 1e-9);
        $this->assertEqualsWithDelta(0.024, $row->spent_usd, 1e-9);
        $this->assertSame(
            ['committed', 'released', 'expired'],
            [$a->fresh()->status, $c->fresh()->status, $d->fresh()->status],
        );
        // Ledger: spent equals the sum of settled reservations.
        $this->assertEqualsWithDelta($row->spent_usd, (float) AiBudgetReservation::sum('actual_usd'), 1e-9);
    }

    public function test_limit_change_is_audited_and_applies_today(): void
    {
        $this->budget()->setDailyLimit(0.25, null);

        $this->assertEqualsWithDelta(0.25, $this->budget()->row()->limit_usd, 1e-9);
        $this->assertDatabaseHas('activity_logs', ['action' => 'ai.budget.limit_changed']);
        $this->assertSame('available', $this->budget()->status()['status']);
    }

    public function test_status_reports_near_limit_and_exhausted(): void
    {
        $this->budget()->row()->update(['spent_usd' => 0.085]);
        $this->assertSame('near_limit', $this->budget()->status()['status']);
        $this->budget()->row()->update(['spent_usd' => 0.10]);
        $this->assertSame('exhausted', $this->budget()->status()['status']);
    }

    // ------------------------------------------------------------ router

    public function test_routine_tasks_use_gemini_and_log_usage(): void
    {
        $this->gemini(['answer' => 'yes', 'n' => 3]);

        $result = app(AIProviderRouter::class)->run($this->request(AiTaskType::LeadScoring));

        $this->assertSame(AiProvider::Gemini, $result->provider);
        $this->assertSame([], $this->claude->sent);
        $log = AiUsageLog::sole();
        $this->assertSame('success', $log->status);
        $this->assertSame([800, 250], [$log->input_tokens, $log->output_tokens]);   // thinking tokens are billed as output
        Http::assertSent(fn ($r) => $r->hasHeader('x-goog-api-key', 'test-key')
            && $r['generationConfig']['responseMimeType'] === 'application/json'
            && isset($r['generationConfig']['responseJsonSchema']));
    }

    public function test_high_scores_escalate_to_claude_and_cost_is_charged_to_the_budget(): void
    {
        $this->claude->queue = [['answer' => 'deep', 'n' => 1]];

        $result = app(AIProviderRouter::class)->run($this->request(), null, ['score' => 80]);

        $this->assertSame(AiProvider::Claude, $result->provider);
        $cfg = AiProviderConfig::for(AiProvider::Claude);
        $expected = $cfg->cost(1000, 500);   // $4/$20 per MTok → $0.014
        $row = $this->budget()->row();
        $this->assertEqualsWithDelta($expected, $row->spent_usd, 1e-9);
        $this->assertEqualsWithDelta(0, $row->reserved_usd, 1e-9);
        $this->assertSame('committed', AiBudgetReservation::sole()->status);
    }

    public function test_low_scores_stay_on_gemini_even_for_complex_qualification(): void
    {
        $this->gemini(['answer' => 'ok', 'n' => 2]);

        $result = app(AIProviderRouter::class)->run($this->request(), null, ['score' => 40]);

        $this->assertSame(AiProvider::Gemini, $result->provider);
        $this->assertSame(0, AiBudgetReservation::count());
    }

    public function test_budget_exhaustion_falls_back_to_gemini(): void
    {
        $this->budget()->row()->update(['spent_usd' => 0.095]);
        $this->gemini(['answer' => 'fallback', 'n' => 1]);

        $result = app(AIProviderRouter::class)->run($this->request(), null, ['force_claude' => true]);

        $this->assertSame(AiProvider::Gemini, $result->provider);
        $this->assertSame('budget', $result->fallbackReason);
        $this->assertSame([], $this->claude->sent);
        $this->assertDatabaseHas('ai_usage_logs', ['provider' => 'claude', 'status' => 'budget_rejected']);
        $this->assertDatabaseHas('ai_usage_logs', ['provider' => 'gemini', 'status' => 'success', 'fallback_reason' => 'budget']);
    }

    public function test_budget_exhaustion_without_fallback_waits_for_the_reset(): void
    {
        AiTaskSetting::for(AiTaskType::ComplexQualification)->update(['allow_gemini_fallback' => false]);
        $this->budget()->row()->update(['spent_usd' => 0.10]);

        $this->expectException(AwaitingBudgetException::class);
        app(AIProviderRouter::class)->run($this->request(), null, ['force_claude' => true]);
    }

    public function test_claude_refusal_and_invalid_output_fall_back_to_gemini(): void
    {
        $this->gemini(['answer' => 'g', 'n' => 1]);
        $router = app(AIProviderRouter::class);

        $this->claude->queue = ['refusal'];
        $this->assertSame('claude_refused', $router->run($this->request(), null, ['force_claude' => true])->fallbackReason);

        $this->claude->queue = [['answer' => 'missing n']];
        $this->assertSame('invalid_output', $router->run($this->request(), null, ['force_claude' => true])->fallbackReason);

        // Both Claude calls were paid for and committed.
        $this->assertSame(2, AiBudgetReservation::where('status', 'committed')->count());
    }

    public function test_claude_errors_release_or_charge_the_reservation(): void
    {
        $this->gemini(['answer' => 'g', 'n' => 1]);
        $router = app(AIProviderRouter::class);

        $this->claude->queue = [new AiProviderException('overloaded', mayHaveBeenBilled: false, retryable: true)];
        $router->run($this->request(), null, ['force_claude' => true]);
        $this->assertSame('released', AiBudgetReservation::latest('id')->first()->status);
        $this->assertEqualsWithDelta(0, $this->budget()->row()->spent_usd, 1e-9);

        $this->claude->queue = [new AiProviderException('timeout', mayHaveBeenBilled: true, retryable: true)];
        $router->run($this->request(), null, ['force_claude' => true]);
        $last = AiBudgetReservation::latest('id')->first();
        $this->assertSame('committed', $last->status);
        $this->assertEqualsWithDelta($last->estimated_usd, $this->budget()->row()->spent_usd, 1e-9);
    }

    public function test_bad_gemini_output_is_retried_then_sent_for_review(): void
    {
        $this->gemini('not json');

        try {
            app(AIProviderRouter::class)->run($this->request(AiTaskType::LeadScoring));
            $this->fail('expected AiUnavailableException');
        } catch (AiUnavailableException) {
        }
        $this->assertSame(2, AiUsageLog::where('status', 'invalid_output')->count());
    }

    public function test_estimate_uses_max_tokens_and_the_safety_margin(): void
    {
        $cfg = AiProviderConfig::for(AiProvider::Claude);   // $4 / $20 per MTok
        $estimate = app(AIProviderRouter::class)->estimate($cfg, 2000, 2000);

        $this->assertEqualsWithDelta((2000 * 4 + 2000 * 20) / 1e6 * 1.15, $estimate, 1e-9);
    }

    public function test_schema_validator_reports_problems(): void
    {
        $v = new SchemaValidator;
        $schema = $this->request()->schema;

        $this->assertSame([], $v->validate(['answer' => 'a', 'n' => 1], $schema));
        $this->assertNotEmpty($v->validate(['answer' => 1, 'n' => 'x'], $schema));
        $this->assertNotEmpty($v->validate(['answer' => 'a'], $schema));
    }

    public function test_budget_row_is_per_utc_day(): void
    {
        $this->budget()->row()->update(['spent_usd' => 0.10]);
        $this->travelTo(now('UTC')->addDay()->startOfDay()->addMinutes(5));

        $this->assertNotNull($this->budget()->reserve('t', 'm', 0.05));
        $this->assertSame(2, AiDailyBudget::count());
    }
}
