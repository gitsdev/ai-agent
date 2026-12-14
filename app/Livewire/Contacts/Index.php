<?php

namespace App\Livewire\Contacts;

use App\Enums\ContactRole;
use App\Enums\EmailClassification;
use App\Models\Contact;
use App\Models\Country;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Contacts')]
class Index extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $role = '';

    #[Url]
    public string $email = '';

    #[Url]
    public string $country = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Contact::class);
    }

    public function updating(string $name): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $contacts = Contact::query()
            ->with(['company:id,name,country_code,city', 'emails'])
            ->search($this->search)
            ->when($this->role, fn ($q) => $q->where('contact_role', $this->role))
            ->when($this->country, fn ($q) => $q->whereHas('company', fn ($c) => $c->where('country_code', $this->country)))
            ->when($this->email === 'none', fn ($q) => $q->whereDoesntHave('emails'))
            ->when($this->email && $this->email !== 'none', fn ($q) => $q->whereHas('emails', fn ($e) => $e->where('classification', $this->email)))
            ->orderBy('priority')->orderBy('full_name')
            ->paginate(25);

        return view('livewire.contacts.index', [
            'contacts' => $contacts,
            'roles' => ContactRole::options(),
            'emailOptions' => EmailClassification::options() + ['none' => 'No email'],
            'countries' => Country::options(),
        ]);
    }
}
