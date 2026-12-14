<?php

namespace App\Livewire\Companies;

use App\Enums\ExtractionMethod;
use App\Enums\ReviewStatus;
use App\Models\BusinessCategory;
use App\Models\Company;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\Industry;
use App\Services\Audit\ActivityLogger;
use App\Services\Leads\CompanyResolver;
use App\Services\Leads\ProvenanceContext;
use App\Services\Provenance\ProvenanceRecorder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Manual company entry/edit. New entries go through CompanyResolver, so a duplicate
 * opens the existing central record instead of creating a second one.
 */
#[Layout('layouts.app')]
class Edit extends Component
{
    public ?Company $company = null;

    public array $data = [
        'name' => '', 'registered_name' => '', 'website' => '', 'country_code' => '', 'region' => '', 'city' => '',
        'address' => '', 'postal_code' => '', 'phone' => '', 'general_email' => '', 'industry_id' => null,
        'business_category_id' => null, 'description' => '', 'linkedin_url' => '', 'review_status' => 'pending',
    ];

    public function mount(?Company $company = null): void
    {
        if ($company?->exists) {
            $this->authorize('update', $company);
            $this->company = $company;
            $this->data = array_merge($this->data, $company->only(array_keys($this->data)), [
                'phone' => $company->phone_e164,
                'review_status' => $company->review_status->value,
            ]);
            $this->data = array_map(fn ($v) => $v ?? '', $this->data);
        } else {
            $this->authorize('create', Company::class);
        }
    }

    public function updatedDataIndustryId(): void
    {
        $this->data['business_category_id'] = null;
    }

    protected function rules(): array
    {
        return [
            'data.name' => ['required', 'string', 'max:255'],
            'data.registered_name' => ['nullable', 'string', 'max:255'],
            'data.website' => ['nullable', 'string', 'max:500'],
            'data.country_code' => ['required', Rule::exists('countries', 'code')],
            'data.region' => ['nullable', 'string', 'max:120'],
            'data.city' => ['nullable', 'string', 'max:120'],
            'data.address' => ['nullable', 'string', 'max:500'],
            'data.postal_code' => ['nullable', 'string', 'max:20'],
            'data.phone' => ['nullable', 'string', 'max:40'],
            'data.general_email' => ['nullable', 'email', 'max:190'],
            'data.industry_id' => ['nullable', 'exists:industries,id'],
            'data.business_category_id' => ['nullable', 'exists:business_categories,id'],
            'data.description' => ['nullable', 'string', 'max:5000'],
            'data.linkedin_url' => ['nullable', 'url', 'max:500', 'regex:#^https?://([a-z]+\.)?linkedin\.com/#i'],
            'data.review_status' => ['required', Rule::enum(ReviewStatus::class)],
        ];
    }

    protected function messages(): array
    {
        return ['data.linkedin_url.regex' => 'Enter a linkedin.com company URL (added manually; never scraped).'];
    }

    public function save(CompanyResolver $resolver, ProvenanceRecorder $provenance, ActivityLogger $audit): void
    {
        $this->validate();
        $input = array_map(fn ($v) => $v === '' ? null : $v, $this->data);

        if ($input['website'] && ! app(\App\Services\Leads\Normalizer::class)->domain($input['website'])) {
            $this->addError('data.website', 'This is not a business website (social, map or link pages cannot identify a company).');

            return;
        }
        $ctx = new ProvenanceContext(ExtractionMethod::Manual, DataSource::system(DataSource::MANUAL_ENTRY)->id, userId: Auth::id());

        if (! $this->company) {
            [$company, $created] = $resolver->resolve($input, $ctx);
            $audit->log($created ? 'company.created' : 'company.matched_existing', $company);
            session()->flash($created ? 'success' : 'warning', $created
                ? 'Company created.'
                : 'This business already exists (matched by domain, phone or name and city). Opened the existing record; new details filled any empty fields.');
            $this->redirectRoute('companies.show', $company, navigate: true);

            return;
        }

        $attrs = $resolver->prepare($input);
        if (! empty($attrs['primary_domain'])
            && Company::where('primary_domain', $attrs['primary_domain'])->whereKeyNot($this->company->id)->exists()) {
            $this->addError('data.website', 'Another company already uses this domain. Open it instead of creating a duplicate.');

            return;
        }

        // Clearing a field in the form clears it in the record.
        foreach (['registered_name', 'website', 'primary_domain', 'region', 'city', 'address', 'postal_code', 'phone_e164',
            'general_email', 'industry_id', 'business_category_id', 'description', 'linkedin_url'] as $field) {
            $attrs[$field] ??= null;
        }
        $attrs['review_status'] = $input['review_status'];

        $this->company->fill($attrs);
        $dirty = $this->company->getDirty();
        $this->company->save();

        $tracked = array_diff_key($dirty, array_flip(['normalized_name', 'dedupe_key', 'review_status', 'updated_at']));
        $provenance->recordMany($this->company, $tracked, ExtractionMethod::Manual, null, $ctx->dataSourceId);
        $audit->log('company.updated', $this->company, ['fields' => array_keys($dirty)]);

        session()->flash('success', 'Company saved.');
        $this->redirectRoute('companies.show', $this->company, navigate: true);
    }

    public function render()
    {
        return view('livewire.companies.edit', [
            'countries' => Country::options(),
            'industries' => Industry::orderBy('name')->pluck('name', 'id')->all(),
            'categories' => BusinessCategory::when($this->data['industry_id'], fn ($q) => $q->where('industry_id', $this->data['industry_id']))->orderBy('name')->pluck('name', 'id')->all(),
        ])->title($this->company ? 'Edit '.$this->company->name : 'Add company');
    }
}
