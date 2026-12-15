<?php

namespace App\Console\Commands;

use App\Services\AI\AiWorkflow;
use App\Support\Deadline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Cron (every 15 min, offset from the other ticks): run queued AI tasks within a time budget. */
class AiTick extends Command
{
    protected $signature = 'guild:ai-tick {--seconds= : time budget (default from config)}';

    protected $description = 'Run queued AI tasks (website analysis, scoring, qualification) in a bounded batch';

    public function handle(AiWorkflow $workflow): int
    {
        $lock = Cache::lock('guild:ai-tick', (int) config('guild.processing.lock_ttl_seconds'));
        if (! $lock->get()) {
            $this->line('Another AI tick is running.');

            return self::SUCCESS;
        }

        try {
            $seconds = (float) ($this->option('seconds') ?: config('guild.processing.cron_tick_seconds'));
            $stats = $workflow->tick(Deadline::seconds($seconds));
            $this->info("Ran {$stats['run']} AI task(s); {$stats['done']} completed.");
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
