<?php

namespace App\Console\Commands;

use App\Services\Enrichment\EnrichmentRunner;
use App\Support\Deadline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Cron (every 15 min): analyse company websites, one page per step, within a time budget. */
class EnrichmentTick extends Command
{
    protected $signature = 'guild:enrichment-tick {--seconds= : time budget (default from config)}';

    protected $description = 'Continue queued website analyses in a bounded batch';

    public function handle(EnrichmentRunner $runner): int
    {
        $lock = Cache::lock('guild:enrichment-tick', (int) config('guild.processing.lock_ttl_seconds'));
        if (! $lock->get()) {
            $this->line('Another enrichment tick is running.');

            return self::SUCCESS;
        }

        try {
            $seconds = (float) ($this->option('seconds') ?: config('guild.processing.cron_tick_seconds'));
            $stats = $runner->tick(Deadline::seconds($seconds));
            $this->info("Ran {$stats['steps']} step(s); {$stats['finished']} website analysis(es) finished.");
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
