<?php

namespace App\Livewire\Ai;

use App\Enums\AiProvider;
use App\Enums\AiTaskType;
use App\Models\AiProviderConfig;
use App\Models\AiTaskSetting;
use App\Models\Setting;
use App\Services\AI\AIBudgetService;
use App\Services\AI\LeadScoringService;
use App\Services\Audit\ActivityLogger;
use App\Services\Leads\ContactRanker;
use App\Support\Settings as AppSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** AI settings (PRD §9.3–9.6, §8.1): providers and prices, task routing, Claude budget, scoring weights. */
#[Layout('layouts.app')]
#[Title('AI settings')]
class Settings extends Component
{
    public array $providers = [];

    public array $tasks = [];

    public array $weights = [];

    public string $dailyLimit = '';

    public bool $autoQualify = true;

    public string $relevanceService = '';

    public function mount(AIBudgetService $budget, LeadScoringService $scoring, ContactRanker $ranker): void
    {
        $this->authorize('ai.budget.manage');

        foreach (AiProvider::cases() as $p) {
            $c = AiProviderConfig::for($p);
            $this->providers[$p->value] = [
                'model' => $c->model, 'input_price_per_mtok' => (string) $c->input_price_per_mtok, 'output_price_per_mtok' => (string) $c->output_price_per_mtok,
                'is_enabled' => $c->is_enabled, 'requests_per_minute' => (string) ($c->requests_per_minute ?? ''), 'mark_reviewed' => false,
            ];
        }
        foreach (AiTaskType::cases() as $t) {
            $s = AiTaskSetting::for($t);
            $this->tasks[$t->value] = [
                'preferred_provider' => $s->preferred_provider->value, 'escalate_at_score' => (string) ($s->escalate_at_score ?? ''),
                'allow_claude' => $s->allow_claude, 'allow_gemini_fallback' => $s->allow_gemini_fallback,
                'max_tokens' => (string) $s->max_tokens, 'effort' => $s->effort,
            ];
        }
        $this->weights = array_map('strval', $scoring->weights());
        $this->dailyLimit = (string) $budget->dailyLimit();
        $this->autoQualify = (bool) AppSettings::get('qualification.auto');
        $this->relevanceService = $ranker->service();
    }

    public function saveProviders(ActivityLogger $audit): void
    {
        $this->authorize('ai.budget.manage');
        $this->validate([
            'providers.*.model' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9.\-]+$/i'],
            'providers.*.input_price_per_mtok' => ['required', 'numeric', 'min:0', 'max:1000'],
            'providers.*.output_price_per_mtok' => ['required', 'numeric', 'min:0', 'max:1000'],
            'providers.*.requests_per_minute' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        foreach (AiProvider::cases() as $p) {
            $in = $this->providers[$p->value];
            $c = AiProviderConfig::for($p);
            $c->fill([
                'model' => trim($in['model']),
                'input_price_per_mtok' => (float) $in['input_price_per_mtok'],
                'output_price_per_mtok' => (float) $in['output_price_per_mtok'],
                'is_enabled' => (bool) $in['is_enabled'],
                'requests_per_minute' => $in['requests_per_minute'] !== '' ? (int) $in['requests_per_minute'] : null,
            ]);
            if ($in['mark_reviewed'] || $c->isDirty(['input_price_per_mtok', 'output_price_per_mtok'])) {
                $c->prices_reviewed_at = now();
            }
            if ($c->isDirty()) {
                $audit->log('ai.provider.updated', $c, ['changes' => $c->getDirty()], Auth::id());
                $c->save();
            }
            $this->providers[$p->value]['mark_reviewed'] = false;
        }
        session()->flash('success', 'Provider settings saved.');
    }

    public function saveRouting(ActivityLogger $audit): void
    {
        $this->authorize('ai.budget.manage');
        $this->validate([
            'tasks.*.preferred_provider' => ['required', Rule::enum(AiProvider::class)],
            'tasks.*.escalate_at_score' => ['nullable', 'integer', 'min:0', 'max:100'],
            'tasks.*.max_tokens' => ['required', 'integer', 'min:100', 'max:16000'],
            'tasks.*.effort' => ['required', Rule::in(['low', 'medium', 'high'])],
        ]);
        foreach (AiTaskType::cases() as $t) {
            $in = $this->tasks[$t->value];
            $s = AiTaskSetting::for($t);
            $s->fill([
                'preferred_provider' => $in['preferred_provider'],
                'escalate_at_score' => $in['escalate_at_score'] !== '' ? (int) $in['escalate_at_score'] : null,
                'allow_claude' => (bool) $in['allow_claude'] || $in['preferred_provider'] === AiProvider::Claude->value,
                'allow_gemini_fallback' => (bool) $in['allow_gemini_fallback'],
                'max_tokens' => (int) $in['max_tokens'],
                'effort' => $in['effort'],
            ]);
            if ($s->isDirty()) {
                $audit->log('ai.routing.updated', $s, ['task' => $t->value, 'changes' => $s->getDirty()], Auth::id());
                $s->save();
            }
            $this->tasks[$t->value]['allow_claude'] = $s->allow_claude;
        }
        session()->flash('success', 'Task routing saved.');
    }

    public function saveBudget(AIBudgetService $budget, ActivityLogger $audit): void
    {
        $this->authorize('ai.budget.manage');
        $this->validate([
            'dailyLimit' => ['required', 'numeric', 'min:0', 'max:100'],
            'relevanceService' => ['required', Rule::in(array_keys(config('guild.relevance.matrix')))],
        ]);
        if (abs((float) $this->dailyLimit - $budget->dailyLimit()) > 0.0000005) {
            $budget->setDailyLimit((float) $this->dailyLimit, Auth::id());
        }
        foreach (['qualification.auto' => $this->autoQualify, 'relevance.service' => $this->relevanceService] as $key => $value) {
            if (AppSettings::get($key) !== $value) {
                AppSettings::set($key, $value, Auth::id());
                $audit->log('settings.updated', null, ['key' => $key, 'value' => $value], Auth::id());
            }
        }
        Cache::forget(Setting::CACHE_KEY);
        session()->flash('success', 'Budget and automation settings saved.');
    }

    public function saveWeights(LeadScoringService $scoring, ActivityLogger $audit): void
    {
        $this->authorize('ai.budget.manage');
        $this->validate(['weights.*' => ['required', 'integer', 'min:0', 'max:100']]);
        $weights = array_map('intval', $this->weights);
        if (array_sum($weights) !== 100) {
            $this->addError('weights', 'The weights must add up to 100 (currently '.array_sum($weights).').');

            return;
        }
        AppSettings::set('scoring.weights', $weights, Auth::id());
        Cache::forget(Setting::CACHE_KEY);
        $audit->log('scoring.weights_changed', null, ['weights' => $weights], Auth::id());
        $n = $scoring->rescoreAll();
        session()->flash('success', "Weights saved; {$n} lead score(s) recalculated.");
    }

    public function render()
    {
        return view('livewire.ai.settings', [
            'taskTypes' => AiTaskType::cases(),
            'configs' => collect(AiProvider::cases())->mapWithKeys(fn ($p) => [$p->value => AiProviderConfig::for($p)]),
            'keys' => ['claude' => filled(config('guild.ai.claude.api_key')), 'gemini' => filled(config('guild.ai.gemini.api_key'))],
            'labels' => LeadScoringService::LABELS,
            'services' => array_keys(config('guild.relevance.matrix')),
        ]);
    }
}
