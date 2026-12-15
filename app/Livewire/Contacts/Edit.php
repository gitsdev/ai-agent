<?php

namespace App\Livewire\Contacts;

use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Enums\EmailClassification;
use App\Enums\ExtractionMethod;
use App\Models\Contact;
use App\Models\ContactEmail;
use App\Models\DataSource;
use App\Services\Audit\ActivityLogger;
use App\Services\Leads\EmailService;
use App\Services\Leads\EmailVerificationService;
use App\Services\Leads\Normalizer;
use App\Services\Leads\ProvenanceContext;
use App\Services\Provenance\ProvenanceRecorder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Edit extends Component
{
    public Contact $contact;

    public array $data = [];

    public string $newEmail = '';

    public string $newEmailClassification = 'published';

    public function mount(Contact $contact): void
    {
        $this->authorize('update', $contact);
        $this->contact = $contact->load('company');
        $this->data = [
            'full_name' => $contact->full_name,
            'job_title' => (string) $contact->job_title,
            'contact_role' => $contact->contact_role->value,
            'status' => $contact->status->value,
            'phone' => (string) $contact->phone_e164,
            'linkedin_url' => (string) $contact->linkedin_url,
        ];
    }

    public function save(Normalizer $normalizer, ProvenanceRecorder $provenance, ActivityLogger $audit): void
    {
        $this->validate([
            'data.full_name' => ['required', 'string', 'max:190'],
            'data.job_title' => ['nullable', 'string', 'max:190'],
            'data.contact_role' => ['required', Rule::in(ContactRole::values())],
            'data.status' => ['required', Rule::in(ContactStatus::values())],
            'data.phone' => ['nullable', 'string', 'max:40'],
            'data.linkedin_url' => ['nullable', 'url', 'max:500', 'regex:#^https?://([a-z]+\.)?linkedin\.com/#i'],
        ]);

        $normalized = $normalizer->personName($this->data['full_name']);
        if (Contact::where('company_id', $this->contact->company_id)->where('normalized_name', $normalized)->whereKeyNot($this->contact->id)->exists()) {
            $this->addError('data.full_name', 'This company already has a contact with this name.');

            return;
        }

        $this->contact->fill([
            'full_name' => trim($this->data['full_name']),
            'normalized_name' => $normalized,
            'job_title' => $this->data['job_title'] ?: null,
            'contact_role' => ContactRole::from($this->data['contact_role']),
            'status' => ContactStatus::from($this->data['status']),
            'phone_e164' => $normalizer->phone($this->data['phone'], $this->contact->company->country_code),
            'linkedin_url' => $this->data['linkedin_url'] ?: null,
        ]);
        $dirty = $this->contact->getDirty();
        $this->contact->save();
        app(\App\Services\Leads\ContactRanker::class)->refresh($this->contact->company);

        $tracked = array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : $v,
            array_diff_key($dirty, array_flip(['normalized_name', 'priority', 'status', 'updated_at'])));
        $provenance->recordMany($this->contact, $tracked, ExtractionMethod::Manual, null, DataSource::system(DataSource::MANUAL_ENTRY)->id);
        $audit->log('contact.updated', $this->contact, ['fields' => array_keys($dirty)]);
        session()->flash('success', 'Contact saved.');
    }

    public function addEmail(EmailService $emails): void
    {
        $this->validate([
            'newEmail' => ['required', 'email', 'max:190'],
            'newEmailClassification' => ['required', Rule::in(EmailClassification::manuallyAssignable())],
        ]);
        $ctx = new ProvenanceContext(ExtractionMethod::Manual, DataSource::system(DataSource::MANUAL_ENTRY)->id, userId: Auth::id());
        $saved = $emails->attach($this->contact->company, $this->contact, $this->newEmail, EmailClassification::from($this->newEmailClassification), $ctx);
        $saved ? $this->reset('newEmail') : $this->addError('newEmail', 'This address belongs to another company.');
    }

    public function verifyEmail(int $id, EmailVerificationService $svc): void
    {
        $email = $this->contact->emails()->findOrFail($id);
        $svc->markVerified($email, 'manual_confirmation', Auth::id());
    }

    public function deleteEmail(int $id, ActivityLogger $audit): void
    {
        $email = $this->contact->emails()->findOrFail($id);
        $audit->log('email.deleted', $this->contact, ['email' => $email->email]);
        $email->delete();
    }

    public function render()
    {
        return view('livewire.contacts.edit', [
            'emails' => ContactEmail::where('contact_id', $this->contact->id)->get(),
            'roles' => ContactRole::options(),
            'statuses' => ContactStatus::options(),
            'classifications' => collect(EmailClassification::manuallyAssignable())->mapWithKeys(fn ($c) => [$c => ucfirst($c)])->all(),
        ])->title($this->contact->full_name);
    }
}
