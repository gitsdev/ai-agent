<?php

namespace App\Livewire\LeadLists;

use App\Enums\LeadListStatus;
use App\Enums\MembershipStatus;
use App\Models\Company;
use App\Models\LeadList;
use App\Services\Enrichment\EnrichmentRunner;
use App\Services\Leads\LeadListService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Show extends Component
{
    use WithPagination;

    public LeadList $leadList;

    #[Url]
    public string $search = '';

    #[Url]
    public string $membership = '';

    #[Url]
    public string $sort = 'name';

    /** @var list<int> */
    public array $selected = [];

    public ?int $moveTo = null;

    public string $addSearch = '';

    public function mount(LeadList $leadList): void
    {
        $this->authorize('view', $leadList);
        $this->leadList = $leadList->load(['criteria.country', 'criteria.industry', 'criteria.category', 'owner']);
    }

    public function updating(string $name): void
    {
        if (in_array($name, ['search', 'membership'], true)) {
            $this->resetPage();
            $this->selected = [];
        }
    }

    public function setStatus(string $to, LeadListService $svc): void
    {
        $this->authorize('update', $this->leadList);
        try {
            $svc->transition($this->leadList, LeadListStatus::from($to));
            $this->dispatch('list-status-changed')->to(DiscoveryPanel::class);
        } catch (\InvalidArgumentException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function bulk(string $action, LeadListService $svc): void
    {
        $this->authorize('update', $this->leadList);
        $ids = array_map('intval', $this->selected);
        if (! $ids) {
            return;
        }

        $n = match ($action) {
            'include' => $svc->setMembershipStatus($this->leadList, $ids, MembershipStatus::Included),
            'exclude' => $svc->setMembershipStatus($this->leadList, $ids, MembershipStatus::Excluded),
            'finalize' => $svc->setMembershipStatus($this->leadList, $ids, MembershipStatus::Finalized),
            'remove' => $svc->removeCompanies($this->leadList, $ids),
            'analyse' => $this->queueAnalysis($ids),
            'qualify' => $this->queueQualification($ids),
            'move', 'copy' => $this->moveOrCopy($action, $ids, $svc),
            default => 0,
        };

        $this->selected = [];
        session()->flash('success', "{$n} compan".($n === 1 ? 'y' : 'ies').' updated.');
    }

    /** Queue website analysis for the selected companies; cron (or the company page) runs it. */
    private function queueAnalysis(array $ids): int
    {
        abort_unless(Auth::user()->can('discovery.run'), 403);
        $runner = app(EnrichmentRunner::class);

        return Company::whereIn('id', $ids)->get()
            ->filter(fn (Company $c) => $runner->queue($c, Auth::id(), force: true) !== null)
            ->count();
    }

    /** Queue AI qualification for the selected companies (ai-tick runs it). */
    private function queueQualification(array $ids): int
    {
        abort_unless(Auth::user()->can('leads.review'), 403);
        $ai = app(\App\Services\AI\AiWorkflow::class);
        if (! $ai->providersAvailable()) {
            session()->flash('error', 'No AI provider is configured (GEMINI_API_KEY / ANTHROPIC_API_KEY).');

            return 0;
        }
        $companies = Company::whereIn('id', $ids)->get();
        $companies->each(fn (Company $c) => $ai->qualify($c, Auth::id()));

        return $companies->count();
    }

    private function moveOrCopy(string $action, array $ids, LeadListService $svc): int
    {
        $target = LeadList::findOrFail((int) $this->moveTo);
        $this->authorize('update', $target);
        if ($target->is($this->leadList)) {
            return 0;
        }

        return $action === 'move'
            ? $svc->moveCompanies($this->leadList, $target, $ids, Auth::id())
            : $svc->addCompanies($target, $ids, Auth::id(), 'copy');
    }

    public function addCompany(int $companyId, LeadListService $svc): void
    {
        $this->authorize('update', $this->leadList);
        $svc->addCompanies($this->leadList, [$companyId], Auth::id());
        $this->addSearch = '';
    }

    #[On('discovery-updated')]
    public function refreshCompanies(): void
    {
        $this->leadList->refresh();
    }

    public function render()
    {
        $companies = $this->leadList->companies()
            ->with(['category', 'contacts' => fn ($q) => $q->orderBy('priority')->limit(1)])
            ->withCount(['contacts', 'emails'])
            ->search($this->search)
            ->when($this->membership !== '', fn ($q) => $q->wherePivot('status', $this->membership))
            ->when($this->sort === 'score', fn ($q) => $q->orderByRaw('companies.opportunity_score IS NULL')->orderByDesc('companies.opportunity_score'))
            ->orderBy('companies.name')
            ->paginate(25);

        $suggestions = strlen($this->addSearch) >= 2
            ? Company::search($this->addSearch)
                ->whereNotIn('id', $this->leadList->companies()->select('companies.id'))
                ->orderBy('name')->limit(8)->get(['id', 'name', 'city', 'country_code'])
            : collect();

        return view('livewire.lead-lists.show', [
            'companies' => $companies,
            'suggestions' => $suggestions,
            'counts' => $this->leadList->companies()->toBase()
                ->selectRaw('lead_list_companies.status, COUNT(*) as n')->groupBy('lead_list_companies.status')
                ->pluck('n', 'status'),
            'otherLists' => LeadList::whereKeyNot($this->leadList->id)->orderBy('name')->pluck('name', 'id')->all(),
            'svc' => app(LeadListService::class),
        ])->title($this->leadList->name);
    }
}
