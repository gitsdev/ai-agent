<?php

namespace App\Livewire\Companies;

use App\Models\BusinessCategory;
use App\Models\Company;
use App\Models\Country;
use App\Models\Industry;
use App\Models\LeadList;
use App\Services\Leads\LeadListService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Central company database: basic filters. Advanced filtering arrives in Phase 5. */
#[Layout('layouts.app')]
#[Title('Companies')]
class Index extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $country = '';

    #[Url]
    public string $industry = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $website = '';

    #[Url]
    public string $review = '';

    /** @var list<int> */
    public array $selected = [];

    public ?int $targetList = null;

    public function mount(): void
    {
        $this->authorize('viewAny', Company::class);
    }

    public function updating(string $name): void
    {
        if (in_array($name, ['search', 'country', 'industry', 'category', 'website', 'review'], true)) {
            $this->resetPage();
        }
        if ($name === 'industry') {
            $this->category = '';
        }
    }

    public function addToList(LeadListService $svc): void
    {
        $list = LeadList::findOrFail((int) $this->targetList);
        $this->authorize('update', $list);
        $n = $svc->addCompanies($list, array_map('intval', $this->selected), Auth::id());
        $this->selected = [];
        session()->flash('success', "Added {$n} compan".($n === 1 ? 'y' : 'ies')." to \"{$list->name}\".");
    }

    public function render()
    {
        $companies = Company::query()
            ->with(['industry', 'category'])
            ->withCount(['contacts', 'emails', 'leadLists'])
            ->search($this->search)
            ->when($this->country, fn ($q) => $q->where('country_code', $this->country))
            ->when($this->industry, fn ($q) => $q->where('industry_id', $this->industry))
            ->when($this->category, fn ($q) => $q->where('business_category_id', $this->category))
            ->when($this->website === 'with', fn ($q) => $q->whereNotNull('primary_domain'))
            ->when($this->website === 'without', fn ($q) => $q->whereNull('primary_domain'))
            ->when($this->review, fn ($q) => $q->where('review_status', $this->review))
            ->orderBy('name')
            ->paginate(25);

        return view('livewire.companies.index', [
            'companies' => $companies,
            'countries' => Country::options(),
            'industries' => Industry::orderBy('name')->pluck('name', 'id')->all(),
            'categories' => BusinessCategory::when($this->industry, fn ($q) => $q->where('industry_id', $this->industry))->orderBy('name')->pluck('name', 'id')->all(),
            'lists' => LeadList::orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}
