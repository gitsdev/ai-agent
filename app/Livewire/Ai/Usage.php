<?php

namespace App\Livewire\Ai;

use App\Enums\AiTaskStatus;
use App\Models\AiTask;
use App\Models\AiUsageLog;
use App\Services\AI\AIBudgetService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/** AI usage dashboard (PRD §9.7). */
#[Layout('layouts.app')]
#[Title('AI usage')]
class Usage extends Component
{
    #[Url]
    public int $days = 30;

    public function mount(): void
    {
        $this->authorize('ai.usage.view');
    }

    public function render(AIBudgetService $budget)
    {
        $days = in_array($this->days, [1, 7, 30, 90], true) ? $this->days : 30;
        $since = now()->subDays($days);

        $byProvider = AiUsageLog::query()->where('created_at', '>=', $since)
            ->selectRaw("provider, COUNT(*) requests, SUM(status = 'success') ok, SUM(input_tokens) input_tokens, SUM(output_tokens) output_tokens, SUM(cost_usd) cost, AVG(latency_ms) latency")
            ->where('status', '!=', 'budget_rejected')
            ->groupBy('provider')->get()->keyBy('provider');

        $total = max(1, (int) $byProvider->sum('requests'));

        $trend = AiUsageLog::query()->where('created_at', '>=', now()->subDays(30)->startOfDay())
            ->where('status', '!=', 'budget_rejected')
            ->selectRaw('DATE(created_at) d, provider, COUNT(*) n, SUM(cost_usd) cost')
            ->groupBy('d', 'provider')->orderBy('d')->get()
            ->groupBy('d')->map(fn ($rows) => [
                'gemini' => (int) ($rows->firstWhere('provider', 'gemini')->n ?? 0),
                'claude' => (int) ($rows->firstWhere('provider', 'claude')->n ?? 0),
                'cost' => (float) $rows->sum('cost'),
            ]);

        return view('livewire.ai.usage', [
            'budget' => $budget->status(),
            'byProvider' => $byProvider,
            'total' => $total,
            'trend' => $trend,
            'maxDay' => max(1, (int) $trend->max(fn ($d) => $d['gemini'] + $d['claude'])),
            'byTask' => AiUsageLog::query()->where('created_at', '>=', $since)->where('status', '!=', 'budget_rejected')
                ->selectRaw('task_type, provider, COUNT(*) n, SUM(cost_usd) cost')->groupBy('task_type', 'provider')->get(),
            'events' => AiUsageLog::query()->where(fn ($q) => $q->where('status', '!=', 'success')->orWhereNotNull('fallback_reason'))
                ->latest('id')->limit(15)->get(),
            'claudeDays' => DB::table('ai_daily_budgets')->where('provider', 'claude')->orderByDesc('budget_date')->limit(14)->get(),
            'queue' => AiTask::query()->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status'),
            'statuses' => AiTaskStatus::cases(),
        ]);
    }
}
