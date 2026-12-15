<?php

namespace App\Console\Commands;

use App\Services\Discovery\DiscoveryRunner;
use App\Services\Enrichment\EnrichmentRunner;
use Illuminate\Console\Command;

/** Cron (every 15 min): return work from crashed/killed runs to the queue. */
class RecoveryTick extends Command
{
    protected $signature = 'guild:recovery-tick';

    protected $description = 'Recover discovery tasks and website analyses whose processing lease expired';

    public function handle(DiscoveryRunner $discovery, EnrichmentRunner $enrichment): int
    {
        $d = $discovery->recoverExpiredLeases();
        $e = $enrichment->recoverExpiredLeases();
        $this->info("Recovered {$d} discovery task(s) and {$e} website analysis(es).");

        return self::SUCCESS;
    }
}
