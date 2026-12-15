<?php

namespace App\Console\Commands;

use App\Services\AI\AIBudgetService;
use App\Services\AI\AiWorkflow;
use App\Services\Discovery\DiscoveryRunner;
use App\Services\Enrichment\EnrichmentRunner;
use Illuminate\Console\Command;

/** Cron (every 15 min): return work from crashed/killed runs to the queue. */
class RecoveryTick extends Command
{
    protected $signature = 'guild:recovery-tick';

    protected $description = 'Recover discovery tasks, website analyses and AI tasks whose lease expired; expire stale budget reservations';

    public function handle(DiscoveryRunner $discovery, EnrichmentRunner $enrichment, AiWorkflow $ai, AIBudgetService $budget): int
    {
        $d = $discovery->recoverExpiredLeases();
        $e = $enrichment->recoverExpiredLeases();
        $a = $ai->recoverExpiredLeases();
        $r = $budget->expireStale();
        $this->info("Recovered {$d} discovery task(s), {$e} website analysis(es) and {$a} AI task(s); expired {$r} budget reservation(s).");

        return self::SUCCESS;
    }
}
