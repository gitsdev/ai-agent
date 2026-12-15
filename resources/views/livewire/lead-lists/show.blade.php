<div>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $leadList->name }}</h2>
                <p class="text-sm text-gray-500">{{ $leadList->criteria?->locationLabel() }} · {{ $leadList->criteria?->industry?->name ?? 'Any industry' }} · {{ $leadList->criteria?->category?->name ?? 'Any category' }}</p>
            </div>
            <div class="flex items-center gap-2">
                <x-badge :color="$leadList->status->color()" class="text-sm">{{ $leadList->status->label() }}</x-badge>
                @foreach (['active' => $leadList->status->value === 'draft' ? 'Activate' : 'Restart', 'paused' => 'Pause', 'completed' => 'Mark completed'] as $to => $label)
                    @if ($svc->canTransition($leadList, App\Enums\LeadListStatus::from($to)))
                        <x-secondary-button wire:click="setStatus('{{ $to }}')">{{ $label }}</x-secondary-button>
                    @endif
                @endforeach
                <a href="{{ route('lead-lists.edit', $leadList) }}" wire:navigate><x-secondary-button>Edit</x-secondary-button></a>
                <a href="{{ route('imports.create', ['list' => $leadList->id]) }}" wire:navigate><x-primary-button>Import CSV</x-primary-button></a>
            </div>
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <x-flash />

        <div class="grid gap-4 md:grid-cols-4">
            @foreach (['included' => 'Included', 'finalized' => 'Finalized', 'excluded' => 'Excluded'] as $k => $label)
                <div class="bg-white shadow-sm sm:rounded-lg p-4">
                    <div class="text-xs uppercase text-gray-500">{{ $label }}</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ number_format($counts[$k] ?? 0) }}</div>
                </div>
            @endforeach
            <div class="bg-white shadow-sm sm:rounded-lg p-4 text-sm text-gray-600">
                <div class="text-xs uppercase text-gray-500">Target roles</div>
                {{ collect($leadList->criteria?->target_roles ?? [])->map(fn ($r) => App\Enums\ContactRole::from($r)->label())->implode(', ') }}
            </div>
        </div>

        <livewire:lead-lists.discovery-panel :lead-list="$leadList" :key="'discovery-'.$leadList->id" />

        <x-card title="Add an existing company">
            <x-text-input wire:model.live.debounce.300ms="addSearch" placeholder="Search companies by name, domain or city…" class="w-full text-sm" />
            @if ($suggestions->isNotEmpty())
                <ul class="mt-2 divide-y divide-gray-100 border rounded">
                    @foreach ($suggestions as $s)
                        <li class="flex items-center justify-between px-3 py-2 text-sm">
                            <span>{{ $s->name }} <span class="text-gray-500">{{ $s->city }} {{ $s->country_code }}</span></span>
                            <button wire:click="addCompany({{ $s->id }})" class="text-indigo-600 hover:underline">Add</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <div class="flex flex-wrap items-center gap-3">
            <x-text-input wire:model.live.debounce.300ms="search" placeholder="Filter companies…" class="w-64 text-sm" />
            <x-select wire:model.live="membership" :options="App\Enums\MembershipStatus::options()" placeholder="All memberships" />
            @if (count($selected))
                <div class="flex flex-wrap items-center gap-2 rounded bg-indigo-50 px-3 py-2 text-sm">
                    <span class="font-medium">{{ count($selected) }} selected:</span>
                    <button wire:click="bulk('finalize')" class="text-indigo-700 hover:underline">Finalize</button>
                    <button wire:click="bulk('include')" class="text-indigo-700 hover:underline">Include</button>
                    <button wire:click="bulk('exclude')" class="text-indigo-700 hover:underline">Exclude</button>
                    @can('leads.review')<button wire:click="bulk('qualify')" class="text-indigo-700 hover:underline" title="Queue AI website analysis and lead scoring">Qualify with AI</button>@endcan
                    @can('discovery.run')<button wire:click="bulk('analyse')" class="text-indigo-700 hover:underline" title="Queue website analysis (companies with a website)">Analyse websites</button>@endcan
                    <button wire:click="bulk('remove')" wire:confirm="Remove the selected companies from this list? The company records are kept." class="text-red-700 hover:underline">Remove</button>
                    <x-select wire:model="moveTo" :options="$otherLists" placeholder="Other list…" class="py-1" />
                    <button wire:click="bulk('move')" class="text-indigo-700 hover:underline">Move</button>
                    <button wire:click="bulk('copy')" class="text-indigo-700 hover:underline">Copy</button>
                </div>
            @endif
        </div>

        <x-table>
            <x-slot name="head">
                <tr>
                    <th class="px-4 py-3 w-8"></th>
                    <th class="px-4 py-3">Company</th>
                    <th class="px-4 py-3">Location</th>
                    <th class="px-4 py-3">Category</th>
                    <th class="px-4 py-3 text-right"><button wire:click="$set('sort', '{{ $sort === 'score' ? 'name' : 'score' }}')" class="uppercase hover:underline" title="Sort by lead score">Score {{ $sort === 'score' ? '↓' : '' }}</button></th>
                    <th class="px-4 py-3">Top contact</th>
                    <th class="px-4 py-3 text-right">Contacts / emails</th>
                    <th class="px-4 py-3">Membership</th>
                </tr>
            </x-slot>
            @forelse ($companies as $c)
                <tr wire:key="lc-{{ $c->id }}" class="{{ $c->pivot->status->value === 'excluded' ? 'opacity-50' : '' }}">
                    <td class="px-4 py-3"><input type="checkbox" value="{{ $c->id }}" wire:model.live="selected" class="rounded border-gray-300 text-indigo-600"></td>
                    <td class="px-4 py-3">
                        <a href="{{ route('companies.show', $c) }}" wire:navigate class="font-medium text-indigo-700 hover:underline">{{ $c->name }}</a>
                        @if ($c->primary_domain)<div class="text-xs text-gray-500">{{ $c->primary_domain }}</div>@endif
                    </td>
                    <td class="px-4 py-3">{{ $c->city }} {{ $c->country_code }}</td>
                    <td class="px-4 py-3">{{ $c->category?->name ?? '—' }}</td>
                    <td class="px-4 py-3 text-right tabular-nums">
                        @if ($c->opportunity_score !== null)
                            <x-badge :color="$c->opportunity_score >= 75 ? 'green' : ($c->opportunity_score >= 50 ? 'blue' : 'gray')">{{ $c->opportunity_score }}</x-badge>
                        @else <span class="text-gray-400">—</span> @endif
                    </td>
                    <td class="px-4 py-3">
                        @if ($top = $c->contacts->first())
                            {{ $top->full_name }} <span class="text-xs text-gray-500">{{ $top->contact_role->label() }}</span>
                        @else <span class="text-gray-400">—</span> @endif
                        @if ($c->owner_identified === false)<x-badge color="amber" class="ml-1">no owner</x-badge>@endif
                    </td>
                    <td class="px-4 py-3 text-right tabular-nums">{{ $c->contacts_count }} / {{ $c->emails_count }}</td>
                    <td class="px-4 py-3"><x-badge>{{ $c->pivot->status->label() }}</x-badge> <span class="text-xs text-gray-400">{{ $c->pivot->added_via }}</span></td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-4 py-10 text-center text-gray-500">No companies in this list yet. Start discovery above, add existing companies or import a CSV.</td></tr>
            @endforelse
        </x-table>
        <div>{{ $companies->links() }}</div>
    </div>
</div>
