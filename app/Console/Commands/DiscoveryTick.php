<?php

namespace App\Console\Commands;

use App\Services\Discovery\DiscoveryRunner;
use App\Support\Deadline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Cron (every 15 min): run queued discovery tasks within a short time budget. */
class DiscoveryTick extends Command
{
    protected $signature = 'guild:discovery-tick {--seconds= : time budget (default from config)} {--job= : only this discovery job}';

    protected $description = 'Process queued discovery tasks in a bounded batch';

    public function handle(DiscoveryRunner $runner): int
    {
        $lock = Cache::lock('guild:discovery-tick', (int) config('guild.processing.lock_ttl_seconds'));
        if (! $lock->get()) {
            $this->line('Another discovery tick is running.');

            return self::SUCCESS;
        }

        try {
            $seconds = (float) ($this->option('seconds') ?: config('guild.processing.cron_tick_seconds'));
            $stats = $runner->tick(Deadline::seconds($seconds), $this->option('job') ? (int) $this->option('job') : null);
            $this->info("Processed {$stats['tasks']} task(s), {$stats['candidates']} candidate(s).");
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
