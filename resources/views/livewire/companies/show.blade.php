<div>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $company->name }}</h2>
                <p class="text-sm text-gray-500">
                    {{ collect([$company->city, $company->region, $company->country?->name])->filter()->implode(', ') }}
                    @if ($company->website) · <a href="{{ $company->website }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 hover:underline">{{ $company->primary_domain }}</a>@endif
                </p>
            </div>
            <div class="flex gap-2">
                <a href="{{ route('companies.edit', $company) }}" wire:navigate><x-secondary-button>Edit</x-secondary-button></a>
                @can('delete', $company)
                    <x-danger-button wire:click="deleteCompany" wire:confirm="Permanently delete this company, its contacts, emails and list memberships? This cannot be undone.">Delete</x-danger-button>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8 grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-3"><x-flash /></div>

        @if ($duplicates->isNotEmpty())
            <div class="lg:col-span-3 rounded-lg border border-amber-200 bg-amber-50 p-4">
                <h3 class="font-semibold text-amber-900">Possible duplicate{{ $duplicates->count() > 1 ? 's' : '' }}</h3>
                <p class="text-sm text-amber-800">These records have a very similar name in the same city. Merging moves contacts, emails, list memberships and provenance to the record you keep and fills its blank fields.</p>
                <ul class="mt-2 space-y-2">
                    @foreach ($duplicates as $d)
                        @php $other = $d->company_id === $company->id ? $d->duplicateOf : $d->company; @endphp
                        <li wire:key="dup-{{ $d->id }}" class="flex flex-wrap items-center justify-between gap-2 rounded bg-white px-3 py-2 text-sm">
                            <span>
                                <a href="{{ route('companies.show', $other) }}" wire:navigate class="font-medium text-indigo-700 hover:underline">{{ $other->name }}</a>
                                <span class="text-gray-500">{{ $other->primary_domain }} · {{ $other->city }} {{ $other->country_code }} · {{ $d->similarity }}% similar</span>
                            </span>
                            @can('leads.review')
                                <span class="flex gap-3">
                                    <button wire:click="mergeDuplicate({{ $d->id }}, 'this')" wire:confirm="Merge &quot;{{ $other->name }}&quot; into this company? The other record is deleted." class="text-indigo-700 hover:underline">Keep this, merge other in</button>
                                    <button wire:click="mergeDuplicate({{ $d->id }}, 'other')" wire:confirm="Merge this company into &quot;{{ $other->name }}&quot;? This record is deleted." class="text-indigo-700 hover:underline">Keep other</button>
                                    <button wire:click="dismissDuplicate({{ $d->id }})" class="text-gray-600 hover:underline">Not a duplicate</button>
                                </span>
                            @endcan
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="lg:col-span-2 space-y-6">
            <x-card title="Contacts ({{ $company->contacts->count() }})">
                @forelse ($company->contacts as $p)
                    <div wire:key="ct-{{ $p->id }}" class="py-3 border-b last:border-0 border-gray-100">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <span class="font-medium">{{ $p->full_name }}</span>
                                <span class="text-sm text-gray-500">{{ $p->job_title }}</span>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    <x-badge color="{{ $p->priority === 1 ? 'green' : 'gray' }}">P{{ $p->priority }} · {{ $p->contact_role->label() }}</x-badge>
                                    <x-badge>{{ $p->status->label() }}</x-badge>
                                    @if ($p->linkedin_url)<a href="{{ $p->linkedin_url }}" target="_blank" rel="noopener noreferrer" class="text-xs text-indigo-600 hover:underline">LinkedIn</a>@endif
                                    @if ($p->phone_e164)<span class="text-xs text-gray-600">{{ $p->phone_e164 }}</span>@endif
                                </div>
                            </div>
                            <div class="flex gap-3 text-sm">
                                <a href="{{ route('contacts.edit', $p) }}" wire:navigate class="text-gray-600 hover:text-gray-900">Edit</a>
                                @can('delete', $p)
                                    <button wire:click="deleteContact({{ $p->id }})" wire:confirm="Delete {{ $p->full_name }}?" class="text-red-600">Delete</button>
                                @endcan
                            </div>
                        </div>
                        @foreach ($p->emails as $e)
                            @include('livewire.companies.partials.email-row', ['e' => $e])
                        @endforeach
                    </div>
                @empty
                    <p class="text-sm text-gray-500">No decision-makers identified yet.</p>
                @endforelse

                <form wire:submit="addContact" class="mt-4 grid gap-3 md:grid-cols-3 border-t pt-4">
                    <div><x-text-input wire:model="contact.full_name" placeholder="Full name" class="w-full text-sm" /><x-input-error :messages="$errors->get('contact.full_name')" /></div>
                    <div><x-text-input wire:model="contact.job_title" placeholder="Job title" class="w-full text-sm" /></div>
                    <div><x-select wire:model="contact.contact_role" :options="$roles" placeholder="Role: detect from title" class="w-full" /></div>
                    <div><x-text-input wire:model="contact.email" placeholder="Business email" class="w-full text-sm" /><x-input-error :messages="$errors->get('contact.email')" /></div>
                    <div><x-select wire:model="contact.email_classification" :options="$classifications" class="w-full" /></div>
                    <div><x-text-input wire:model="contact.phone" placeholder="Phone" class="w-full text-sm" /></div>
                    <div class="md:col-span-2"><x-text-input wire:model="contact.linkedin_url" placeholder="LinkedIn URL (manual entry only)" class="w-full text-sm" /><x-input-error :messages="$errors->get('contact.linkedin_url')" /></div>
                    <div><x-primary-button class="w-full justify-center">Add contact</x-primary-button></div>
                </form>
            </x-card>

            <x-card title="Data provenance">
                <x-table>
                    <x-slot name="head"><tr><th class="px-3 py-2">Field</th><th class="px-3 py-2">Value</th><th class="px-3 py-2">Method</th><th class="px-3 py-2">Source</th><th class="px-3 py-2">Retrieved</th></tr></x-slot>
                    @forelse ($company->provenance->take(50) as $pv)
                        <tr>
                            <td class="px-3 py-2">{{ $pv->field }}</td>
                            <td class="px-3 py-2 max-w-xs truncate">{{ $pv->value_snapshot }}</td>
                            <td class="px-3 py-2">{{ $pv->extraction_method->label() }} @if ($pv->is_ai_inference)<x-badge color="amber">AI inference</x-badge>@endif</td>
                            <td class="px-3 py-2 max-w-xs truncate text-gray-600">{{ $pv->source_url ?? $pv->dataSource?->name }}</td>
                            <td class="px-3 py-2 text-gray-500">{{ $pv->retrieved_at->format('Y-m-d') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-3 py-4 text-gray-500">No provenance recorded.</td></tr>
                    @endforelse
                </x-table>
            </x-card>
        </div>

        <div class="space-y-6">
            <x-card title="Details">
                <dl class="space-y-2 text-sm">
                    @foreach (['Registered name' => $company->registered_name, 'Industry' => $company->industry?->name, 'Category' => $company->category?->name, 'Phone' => $company->phone_e164, 'Address' => trim($company->address.' '.$company->postal_code), 'LinkedIn' => $company->linkedin_url, 'Review status' => $company->review_status->label()] as $label => $value)
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">{{ $label }}</dt><dd class="text-right break-all">{{ $value ?: '—' }}</dd></div>
                    @endforeach
                </dl>
                @if ($company->description)<p class="mt-3 text-sm text-gray-700">{{ $company->description }}</p>@endif
            </x-card>

            <x-card title="General emails">
                @forelse ($company->emails as $e)
                    @include('livewire.companies.partials.email-row', ['e' => $e])
                @empty
                    <p class="text-sm text-gray-500">None.</p>
                @endforelse
                <form wire:submit="addGeneralEmail" class="mt-3 flex gap-2">
                    <x-text-input wire:model="generalEmail" placeholder="info@…" class="flex-1 text-sm" />
                    <x-select wire:model="generalEmailClassification" :options="$classifications" />
                    <x-secondary-button type="submit">Add</x-secondary-button>
                </form>
                <x-input-error :messages="$errors->get('generalEmail')" class="mt-1" />
            </x-card>

            <x-card title="Lead lists">
                <ul class="space-y-1 text-sm">
                    @forelse ($company->leadLists as $l)
                        <li class="flex justify-between"><a href="{{ route('lead-lists.show', $l) }}" wire:navigate class="text-indigo-700 hover:underline">{{ $l->name }}</a><x-badge>{{ $l->pivot->status->label() }}</x-badge></li>
                    @empty
                        <li class="text-gray-500">Not in any list.</li>
                    @endforelse
                </ul>
                @if ($availableLists)
                    <div class="mt-3 flex gap-2">
                        <x-select wire:model="listId" :options="$availableLists" placeholder="Add to list…" class="flex-1" />
                        <x-secondary-button wire:click="addToList">Add</x-secondary-button>
                    </div>
                @endif
            </x-card>
        </div>
    </div>
</div>
