<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $company ? 'Edit '.$company->name : 'Add company' }}</h2>
    </x-slot>

    <div class="py-6 max-w-4xl mx-auto sm:px-6 lg:px-8">
        <form wire:submit="save">
            <x-card>
                <div class="grid gap-4 md:grid-cols-2">
                    @php
                        $fields = [
                            'name' => 'Business name', 'registered_name' => 'Registered legal name', 'website' => 'Website',
                            'phone' => 'Business phone', 'general_email' => 'General business email', 'address' => 'Address',
                            'city' => 'City', 'region' => 'Region / state', 'postal_code' => 'Postal code',
                            'linkedin_url' => 'LinkedIn company URL (manual)',
                        ];
                    @endphp
                    @foreach ($fields as $key => $label)
                        <div>
                            <x-input-label :for="$key" :value="$label" />
                            <x-text-input :id="$key" wire:model="data.{{ $key }}" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('data.'.$key)" class="mt-1" />
                        </div>
                    @endforeach
                    <div>
                        <x-input-label value="Country" />
                        <x-select wire:model="data.country_code" :options="$countries" placeholder="Select…" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('data.country_code')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Review status" />
                        <x-select wire:model="data.review_status" :options="App\Enums\ReviewStatus::options()" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label value="Industry" />
                        <x-select wire:model.live="data.industry_id" :options="$industries" placeholder="—" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label value="Category" />
                        <x-select wire:model="data.business_category_id" :options="$categories" placeholder="—" class="mt-1 block w-full" />
                    </div>
                    <div class="md:col-span-2">
                        <x-input-label value="Description" />
                        <textarea wire:model="data.description" rows="3" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm"></textarea>
                    </div>
                </div>
            </x-card>
            <div class="mt-4 flex justify-end gap-3">
                <a href="{{ $company ? route('companies.show', $company) : route('companies.index') }}" wire:navigate><x-secondary-button>Cancel</x-secondary-button></a>
                <x-primary-button>Save</x-primary-button>
            </div>
        </form>
    </div>
</div>
