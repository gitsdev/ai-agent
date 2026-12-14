<?php

namespace App\Livewire\LeadLists;

use App\Enums\ContactRole;
use App\Enums\EmailRequirement;
use App\Enums\WebsiteRequirement;
use App\Livewire\Forms\LeadListForm;
use App\Models\BusinessCategory;
use App\Models\Country;
use App\Models\Industry;
use App\Models\LeadList;
use App\Services\Leads\LeadListService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Create or edit a lead list. */
#[Layout('layouts.app')]
class Edit extends Component
{
    public ?LeadList $leadList = null;

    public LeadListForm $form;

    public function mount(?LeadList $leadList = null): void
    {
        if ($leadList?->exists) {
            $this->authorize('update', $leadList);
            $this->leadList = $leadList->load('criteria');
            $this->form->fillFrom($this->leadList);
        } else {
            $this->authorize('create', LeadList::class);
            $this->leadList = null;
        }
    }

    public function updatedFormIndustryId(): void
    {
        $this->form->business_category_id = null;
    }

    public function save(LeadListService $svc): void
    {
        [$list, $criteria] = $this->form->payload();

        if ($this->leadList) {
            $model = $svc->update($this->leadList, $list, $criteria);
            session()->flash('success', 'Lead list saved.');
        } else {
            $model = $svc->create($list, $criteria, Auth::id());
            session()->flash('success', 'Lead list created as a draft. Add companies or import a CSV, then activate it.');
        }

        $this->redirectRoute('lead-lists.show', $model, navigate: true);
    }

    public function render()
    {
        return view('livewire.lead-lists.edit', [
            'countries' => Country::options(),
            'industries' => Industry::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'categories' => BusinessCategory::where('is_active', true)
                ->when($this->form->industry_id, fn ($q) => $q->where('industry_id', $this->form->industry_id))
                ->orderBy('name')->pluck('name', 'id')->all(),
            'roles' => ContactRole::cases(),
            'websiteOptions' => WebsiteRequirement::options(),
            'emailOptions' => EmailRequirement::options(),
        ])->title($this->leadList ? 'Edit '.$this->leadList->name : 'New lead list');
    }
}
