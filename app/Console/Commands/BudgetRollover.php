<?php

namespace App\Console\Commands;

use App\Services\AI\AIBudgetService;
use App\Services\AI\AiWorkflow;
use Illuminate\Console\Command;

/** Cron (daily, 00:05 UTC): open the new Claude budget day and release work that waited for it. */
class BudgetRollover extends Command
{
    protected $signature = 'guild:budget-rollover';

    protected $description = 'Start the new UTC budget day: expire stale reservations and requeue tasks awaiting budget';

    public function handle(AIBudgetService $budget, AiWorkflow $workflow): int
    {
        $expired = $budget->expireStale();
        $row = $budget->row();
        $released = $workflow->releaseAwaitingBudget();
        $this->info("Budget day {$row->budget_date->toDateString()} open (limit \${$row->limit_usd}); expired {$expired} reservation(s); {$released} task(s) requeued.");

        return self::SUCCESS;
    }
}
