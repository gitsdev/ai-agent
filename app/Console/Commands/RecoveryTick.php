<?php

namespace App\Console\Commands;

use App\Services\Discovery\DiscoveryRunner;
use Illuminate\Console\Command;

/** Cron (every 15 min): return work from crashed/killed runs to the queue. */
class RecoveryTick extends Command
{
    protected $signature = 'guild:recovery-tick';

    protected $description = 'Recover discovery tasks whose processing lease expired';

    public function handle(DiscoveryRunner $runner): int
    {
        $n = $runner->recoverExpiredLeases();
        $this->info("Recovered {$n} discovery task(s).");

        return self::SUCCESS;
    }
}
