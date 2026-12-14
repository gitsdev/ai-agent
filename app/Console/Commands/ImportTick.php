<?php

namespace App\Console\Commands;

use App\Services\Imports\CsvImportService;
use App\Support\Deadline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Cron: continue CSV imports in a bounded run. */
class ImportTick extends Command
{
    protected $signature = 'guild:import-tick {--seconds= : time budget (default from config)}';

    protected $description = 'Process queued CSV import rows within a short time budget';

    public function handle(CsvImportService $imports): int
    {
        $lock = Cache::lock('guild:import-tick', (int) config('guild.processing.lock_ttl_seconds'));
        if (! $lock->get()) {
            $this->line('Another import tick is running.');

            return self::SUCCESS;
        }

        try {
            $seconds = (float) ($this->option('seconds') ?: config('guild.processing.cron_tick_seconds'));
            $rows = $imports->tick(Deadline::seconds($seconds));
            $this->info("Imported {$rows} row(s).");
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
