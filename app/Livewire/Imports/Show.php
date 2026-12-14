<?php

namespace App\Livewire\Imports;

use App\Models\CsvImport;
use App\Services\Imports\CsvImportService;
use App\Support\Deadline;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Import progress. While the page is open, each poll processes one bounded chunk
 * (browser-driven processing, PLAN §1); cron continues it otherwise.
 */
#[Layout('layouts.app')]
class Show extends Component
{
    public CsvImport $import;

    public function mount(CsvImport $import): void
    {
        $this->authorize('view', $import);
        $this->import = $import;
    }

    public function processChunk(CsvImportService $svc): void
    {
        if (! $this->import->isFinished()) {
            $svc->processChunk($this->import, Deadline::seconds((float) config('guild.processing.manual_tick_seconds')));
        }
        $this->import->refresh();
    }

    public function render()
    {
        return view('livewire.imports.show')->title('Import '.$this->import->original_filename);
    }
}
