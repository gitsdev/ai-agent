<?php

namespace App\Livewire\Companies;

use App\Enums\ContactRole;
use App\Enums\EmailClassification;
use App\Enums\ExtractionMethod;
use App\Models\Company;
use App\Models\CompanyDuplicateCandidate;
use App\Models\ContactEmail;
use App\Models\DataSource;
use App\Models\LeadList;
use App\Services\Audit\ActivityLogger;
use App\Services\Leads\CompanyMerger;
use App\Services\Leads\ContactResolver;
use App\Services\Leads\EmailService;
use App\Services\Leads\EmailVerificationService;
use App\Services\Leads\LeadListService;
use App\Services\Leads\ProvenanceContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Show extends Component
{
    public Company $company;

    /** New contact form. */
    public array $contact = ['full_name' => '', 'job_title' => '', 'contact_role' => '', 'email' => '', 'email_classification' => 'published', 'phone' => '', 'linkedin_url' => ''];

    public string $generalEmail = '';

    public string $generalEmailClassification = 'published';

    public ?int $listId = null;

    public function mount(Company $company): void
    {
        $this->authorize('view', $company);
        $this->company = $company;
    }

    private function ctx(): ProvenanceContext
    {
        return new ProvenanceContext(ExtractionMethod::Manual, DataSource::system(DataSource::MANUAL_ENTRY)->id, userId: Auth::id());
    }

    public function addContact(ContactResolver $contacts, EmailService $emails): void
    {
        $this->authorize('update', $this->company);
        $this->validate([
            'contact.full_name' => ['required', 'string', 'max:190'],
            'contact.job_title' => ['nullable', 'string', 'max:190'],
            'contact.contact_role' => ['nullable', Rule::in(ContactRole::values())],
            'contact.email' => ['nullable', 'email', 'max:190'],
            'contact.email_classification' => ['required', Rule::in(EmailClassification::manuallyAssignable())],
            'contact.phone' => ['nullable', 'string', 'max:40'],
            'contact.linkedin_url' => ['nullable', 'url', 'max:500', 'regex:#^https?://([a-z]+\.)?linkedin\.com/#i'],
        ], ['contact.linkedin_url.regex' => 'Enter a linkedin.com profile URL (manual entry only).']);

        [$contact, $created] = $contacts->resolve($this->company, $this->contact, $this->ctx());
        if ($this->contact['email']) {
            $saved = $emails->attach($this->company, $contact, $this->contact['email'], EmailClassification::from($this->contact['email_classification']), $this->ctx());
            if (! $saved) {
                session()->flash('warning', 'That email address already belongs to a different company, so it was not added.');
            }
        }
        $this->reset('contact');
        session()->flash('success', $created ? "Added {$contact->full_name}." : "{$contact->full_name} already existed; details updated.");
    }

    public function addGeneralEmail(EmailService $emails): void
    {
        $this->authorize('update', $this->company);
        $this->validate([
            'generalEmail' => ['required', 'email', 'max:190'],
            'generalEmailClassification' => ['required', Rule::in(EmailClassification::manuallyAssignable())],
        ]);
        $saved = $emails->attach($this->company, null, $this->generalEmail, EmailClassification::from($this->generalEmailClassification), $this->ctx());
        $saved ? $this->reset('generalEmail') : $this->addError('generalEmail', 'This address belongs to another company.');
    }

    public function verifyEmail(int $id, EmailVerificationService $svc): void
    {
        $this->authorize('update', $this->company);
        $email = ContactEmail::where('company_id', $this->company->id)->findOrFail($id);
        $svc->markVerified($email, 'manual_confirmation', Auth::id());
        session()->flash('success', "{$email->email} marked as verified (manual confirmation, logged).");
    }

    public function deleteEmail(int $id, ActivityLogger $audit): void
    {
        $this->authorize('update', $this->company);
        $email = ContactEmail::where('company_id', $this->company->id)->findOrFail($id);
        $audit->log('email.deleted', $this->company, ['email' => $email->email]);
        $email->delete();
    }

    public function deleteContact(int $id, ActivityLogger $audit): void
    {
        $contact = $this->company->contacts()->findOrFail($id);
        $this->authorize('delete', $contact);
        $audit->log('contact.deleted', $this->company, ['name' => $contact->full_name]);
        $contact->delete();
    }

    public function addToList(LeadListService $svc): void
    {
        $list = LeadList::findOrFail((int) $this->listId);
        $this->authorize('update', $list);
        $svc->addCompanies($list, [$this->company->id], Auth::id());
        $this->listId = null;
    }

    /** Possible duplicates found by fuzzy matching, in either direction, still awaiting review. */
    private function pendingDuplicates()
    {
        return CompanyDuplicateCandidate::with(['company:id,name,primary_domain,city,country_code', 'duplicateOf:id,name,primary_domain,city,country_code'])
            ->where('status', 'open')
            ->where(fn ($q) => $q->where('company_id', $this->company->id)->orWhere('duplicate_of_id', $this->company->id))
            ->get();
    }

    /** $keep = 'this' keeps this record and merges the other into it; 'other' does the reverse. */
    public function mergeDuplicate(int $candidateId, string $keep, CompanyMerger $merger): void
    {
        abort_unless(Auth::user()->can('leads.review'), 403);
        $candidate = $this->pendingDuplicates()->firstWhere('id', $candidateId) ?? abort(404);
        $other = $candidate->company_id === $this->company->id ? $candidate->duplicateOf : $candidate->company;
        $this->authorize('update', $this->company);
        $this->authorize('update', $other);

        if ($keep === 'this') {
            $merger->merge($other, $this->company, Auth::id());
            session()->flash('success', "Merged \"{$other->name}\" into this company.");
        } else {
            $kept = $merger->merge($this->company, $other, Auth::id());
            session()->flash('success', "Merged into \"{$kept->name}\".");
            $this->redirectRoute('companies.show', $kept, navigate: true);
        }
    }

    public function dismissDuplicate(int $candidateId, CompanyMerger $merger): void
    {
        abort_unless(Auth::user()->can('leads.review'), 403);
        $candidate = $this->pendingDuplicates()->firstWhere('id', $candidateId) ?? abort(404);
        $merger->dismiss($candidate, Auth::id());
    }

    public function deleteCompany(ActivityLogger $audit): void
    {
        $this->authorize('delete', $this->company);
        $audit->log('company.deleted', null, ['id' => $this->company->id, 'name' => $this->company->name, 'domain' => $this->company->primary_domain]);
        $this->company->delete();
        session()->flash('success', 'Company and its contacts were permanently deleted.');
        $this->redirectRoute('companies.index', navigate: true);
    }

    public function render()
    {
        $this->company->load([
            'country', 'industry', 'category',
            'contacts.emails',
            'emails' => fn ($q) => $q->whereNull('contact_id'),
            'leadLists',
            'provenance.dataSource',
        ]);

        return view('livewire.companies.show', [
            'roles' => collect(ContactRole::cases())->mapWithKeys(fn ($r) => [$r->value => $r->label()])->all(),
            'classifications' => collect(EmailClassification::manuallyAssignable())->mapWithKeys(fn ($c) => [$c => ucfirst($c)])->all(),
            'duplicates' => $this->pendingDuplicates(),
            'availableLists' => LeadList::whereNotIn('id', $this->company->leadLists->pluck('id'))->orderBy('name')->pluck('name', 'id')->all(),
        ])->title($this->company->name);
    }
}
