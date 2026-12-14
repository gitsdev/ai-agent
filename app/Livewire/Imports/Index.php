<?php

namespace App\Livewire\Imports;

use App\Models\CsvImport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('CSV imports')]
class Index extends Component
{
    use WithPagination;

    public function mount(): void
    {
        $this->authorize('viewAny', CsvImport::class);
    }

    public function render()
    {
        return view('livewire.imports.index', [
            'imports' => CsvImport::with(['user', 'leadList'])->latest()->paginate(20),
        ]);
    }
}
