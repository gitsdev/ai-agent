<?php

namespace App\Livewire\LeadLists;

use App\Enums\LeadListStatus;
use App\Models\LeadList;
use App\Services\Leads\LeadListService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Lead lists')]
class Index extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = '';

    public function mount(): void
    {
        $this->authorize('viewAny', LeadList::class);
    }

    public function updating(string $name): void
    {
        if (in_array($name, ['search', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function duplicate(int $id, LeadListService $svc): void
    {
        $list = LeadList::findOrFail($id);
        $this->authorize('create', LeadList::class);
        $copy = $svc->duplicate($list, Auth::id());
        session()->flash('success', "Created \"{$copy->name}\" as a draft.");
        $this->redirectRoute('lead-lists.edit', $copy, navigate: true);
    }

    public function setStatus(int $id, string $to, LeadListService $svc): void
    {
        $list = LeadList::findOrFail($id);
        $this->authorize('update', $list);
        try {
            $svc->transition($list, LeadListStatus::from($to));
            session()->flash('success', "\"{$list->name}\" is now {$list->status->label()}.");
        } catch (\InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function render()
    {
        $lists = LeadList::query()
            ->with(['criteria.country', 'criteria.industry', 'criteria.category', 'owner'])
            ->withCount([
                'companies',
                'companies as included_count' => fn ($q) => $q->whereIn('lead_list_companies.status', ['included', 'finalized']),
            ])
            ->when($this->search !== '', fn ($q) => $q->where('name', 'like', '%'.$this->search.'%'))
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->latest('updated_at')
            ->paginate(20);

        return view('livewire.lead-lists.index', [
            'lists' => $lists,
            'statuses' => LeadListStatus::options(),
            'svc' => app(LeadListService::class),
        ]);
    }
}
