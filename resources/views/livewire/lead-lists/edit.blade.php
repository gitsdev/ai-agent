<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $leadList ? 'Edit lead list' : 'New lead list' }}</h2>
    </x-slot>

    <div class="py-6 max-w-4xl mx-auto sm:px-6 lg:px-8">
        <form wire:submit="save" class="space-y-6">
            <x-card title="List">
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <x-input-label for="name" value="List name" />
                        <x-text-input id="name" wire:model="form.name" class="mt-1 block w-full" placeholder="Singapore Restaurant Owners" />
                        <x-input-error :messages="$errors->get('form.name')" class="mt-1" />
                    </div>
                    <div class="md:col-span-2">
                        <x-input-label for="description" value="Description (optional)" />
                        <textarea id="description" wire:model="form.description" rows="2" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm"></textarea>
                    </div>
                </div>
            </x-card>

            <x-card title="Target market">
                <div class="grid gap-4 md:grid-cols-3">
                    <div>
                        <x-input-label for="country" value="Country" />
                        <x-select id="country" wire:model="form.country_code" :options="$countries" placeholder="Select…" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('form.country_code')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="region" value="Region / state (blank = whole country)" />
                        <x-text-input id="region" wire:model="form.region" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label for="city" value="City (optional)" />
                        <x-text-input id="city" wire:model="form.city" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label for="industry" value="Industry" />
                        <x-select id="industry" wire:model.live="form.industry_id" :options="$industries" placeholder="Any industry" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label for="category" value="Business category" />
                        <x-select id="category" wire:model="form.business_category_id" :options="$categories" placeholder="Any category" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('form.business_category_id')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="keywords" value="Keywords (comma separated)" />
                        <x-text-input id="keywords" wire:model="form.keywords" class="mt-1 block w-full" placeholder="halal, fine dining" />
                    </div>
                    <div class="md:col-span-2">
                        <x-input-label for="source_urls" value="Source URLs (optional, one per line)" />
                        <textarea id="source_urls" wire:model="form.source_urls" rows="3" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="https://www.example-association.org/members"></textarea>
                        <p class="mt-1 text-xs text-gray-500">Public pages such as association member lists. Discovery reads them politely (robots.txt, rate limits) and only extracts business details. LinkedIn and Google pages are not allowed.</p>
                        <x-input-error :messages="$errors->get('form.source_urls')" class="mt-1" />
                    </div>
                </div>
            </x-card>

            <x-card title="Contacts and data requirements">
                <x-input-label value="Target contact roles (contacted in this priority order)" />
                <div class="mt-2 grid gap-2 md:grid-cols-2">
                    @foreach ($roles as $role)
                        @continue($role === App\Enums\ContactRole::Other)
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" value="{{ $role->value }}" wire:model="form.target_roles" class="rounded border-gray-300 text-indigo-600">
                            <span class="text-gray-400 tabular-nums w-4">{{ $role->priority() }}</span> {{ $role->label() }}
                        </label>
                    @endforeach
                </div>
                <x-input-error :messages="$errors->get('form.target_roles')" class="mt-1" />

                <div class="mt-5 grid gap-4 md:grid-cols-2">
                    <div>
                        <x-input-label value="Website" />
                        <x-select wire:model="form.website_requirement" :options="$websiteOptions" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label value="Email" />
                        <x-select wire:model="form.email_requirement" :options="$emailOptions" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label value="Business status" />
                        <x-select wire:model="form.business_status_requirement" :options="['active' => 'Active (where verifiable)', 'any' => 'Any']" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label for="limit" value="Discovery limit (optional max businesses)" />
                        <x-text-input id="limit" type="number" min="1" wire:model="form.discovery_limit" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('form.discovery_limit')" class="mt-1" />
                    </div>
                </div>
                <p class="mt-4 text-xs text-gray-500">Discovery covers the approved sources only, so it won't find every business in a country.</p>
            </x-card>

            <div class="flex justify-end gap-3">
                <a href="{{ $leadList ? route('lead-lists.show', $leadList) : route('lead-lists.index') }}" wire:navigate><x-secondary-button>Cancel</x-secondary-button></a>
                <x-primary-button>{{ $leadList ? 'Save changes' : 'Create lead list' }}</x-primary-button>
            </div>
        </form>
    </div>
</div>
