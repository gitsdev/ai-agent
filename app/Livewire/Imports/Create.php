<?php

namespace App\Livewire\Imports;

use App\Models\Country;
use App\Models\CsvImport;
use App\Models\LeadList;
use App\Services\Imports\CsvImportService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use RuntimeException;

/** Step 1: upload. Step 2: map columns and choose options. */
#[Layout('layouts.app')]
#[Title('Import CSV')]
class Create extends Component
{
    use WithFileUploads;

    public $file;

    public ?CsvImport $import = null;

    /** @var array<string, int|string|null> */
    public array $mapping = [];

    #[Url(as: 'list')]
    public ?int $leadListId = null;

    public string $defaultCountry = '';

    public string $emailClassification = 'published';

    public string $sourceNote = '';

    public bool $confirmLawful = false;

    public function mount(): void
    {
        $this->authorize('create', CsvImport::class);
    }

    public function upload(CsvImportService $svc): void
    {
        $this->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:10240']]);
        try {
            $this->import = $svc->stage($this->file, Auth::id());
        } catch (RuntimeException $e) {
            $this->addError('file', $e->getMessage());

            return;
        }
        $this->mapping = array_map(fn ($v) => $v === null ? '' : $v, $svc->guessMapping($this->import->headers));
        $this->file = null;
    }

    public function start(CsvImportService $svc): void
    {
        $this->validate([
            'leadListId' => ['nullable', 'exists:lead_lists,id'],
            'defaultCountry' => ['nullable', 'exists:countries,code'],
            'emailClassification' => ['required', 'in:published,inferred,unknown'],
            'sourceNote' => ['nullable', 'string', 'max:255'],
            'confirmLawful' => ['accepted'],
        ], ['confirmLawful.accepted' => 'Confirm that Guild may lawfully use this data.']);

        try {
            $svc->configure($this->import, $this->mapping, [
                'lead_list_id' => $this->leadListId ?: null,
                'default_country_code' => $this->defaultCountry ?: null,
                'email_classification' => $this->emailClassification,
                'source_note' => $this->sourceNote ?: null,
            ]);
        } catch (RuntimeException $e) {
            $this->addError('mapping', $e->getMessage());

            return;
        }

        $this->redirectRoute('imports.show', $this->import, navigate: true);
    }

    public function render()
    {
        $fieldLabels = [];
        foreach (array_keys(CsvImportService::FIELDS) as $field) {
            [$group, $name] = explode('.', $field);
            $fieldLabels[$field] = ucfirst($group).': '.str_replace('_', ' ', $name);
        }

        return view('livewire.imports.create', [
            'fieldLabels' => $fieldLabels,
            'columns' => $this->import ? array_combine(array_keys($this->import->headers), $this->import->headers) : [],
            'lists' => LeadList::orderBy('name')->pluck('name', 'id')->all(),
            'countries' => Country::options(),
        ]);
    }
}
