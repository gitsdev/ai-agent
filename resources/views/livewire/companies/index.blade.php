<div>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Companies</h2>
            <a href="{{ route('companies.create') }}" wire:navigate><x-primary-button>Add company</x-primary-button></a>
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8">
        <x-flash />
        <div class="mb-4 flex flex-wrap gap-3">
            <x-text-input wire:model.live.debounce.300ms="search" placeholder="Name, domain or city…" class="w-60 text-sm" />
            <x-select wire:model.live="country" :options="$countries" placeholder="All countries" />
            <x-select wire:model.live="industry" :options="$industries" placeholder="All industries" />
            <x-select wire:model.live="category" :options="$categories" placeholder="All categories" />
            <x-select wire:model.live="website" :options="['with' => 'With website', 'without' => 'Without website']" placeholder="Website: any" />
            <x-select wire:model.live="review" :options="App\Enums\ReviewStatus::options()" placeholder="Review: any" />
        </div>

        @if (count($selected))
            <div class="mb-3 flex items-center gap-2 rounded bg-indigo-50 px-3 py-2 text-sm">
                <span class="font-medium">{{ count($selected) }} selected:</span>
                <x-select wire:model="targetList" :options="$lists" placeholder="Choose a lead list…" class="py-1" />
                <x-primary-button wire:click="addToList" class="py-1">Add to list</x-primary-button>
            </div>
        @endif

        <x-table>
            <x-slot name="head">
                <tr>
                    <th class="px-4 py-3 w-8"></th>
                    <th class="px-4 py-3">Company</th>
                    <th class="px-4 py-3">Location</th>
                    <th class="px-4 py-3">Industry / category</th>
                    <th class="px-4 py-3 text-right">Contacts</th>
                    <th class="px-4 py-3 text-right">Emails</th>
                    <th class="px-4 py-3 text-right">Lists</th>
                    <th class="px-4 py-3">Review</th>
                </tr>
            </x-slot>
            @forelse ($companies as $c)
                <tr wire:key="co-{{ $c->id }}">
                    <td class="px-4 py-3"><input type="checkbox" value="{{ $c->id }}" wire:model.live="selected" class="rounded border-gray-300 text-indigo-600"></td>
                    <td class="px-4 py-3">
                        <a href="{{ route('companies.show', $c) }}" wire:navigate class="font-medium text-indigo-700 hover:underline">{{ $c->name }}</a>
                        <div class="text-xs text-gray-500">{{ $c->primary_domain ?? 'No website' }}</div>
                    </td>
                    <td class="px-4 py-3">{{ $c->city }} {{ $c->country_code }}</td>
                    <td class="px-4 py-3">{{ $c->industry?->name ?? '—' }}<div class="text-xs text-gray-500">{{ $c->category?->name }}</div></td>
                    <td class="px-4 py-3 text-right tabular-nums">{{ $c->contacts_count }}</td>
                    <td class="px-4 py-3 text-right tabular-nums">{{ $c->emails_count }}</td>
                    <td class="px-4 py-3 text-right tabular-nums">{{ $c->lead_lists_count }}</td>
                    <td class="px-4 py-3"><x-badge :color="['pending' => 'yellow', 'approved' => 'green', 'rejected' => 'red'][$c->review_status->value]">{{ $c->review_status->label() }}</x-badge></td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-4 py-10 text-center text-gray-500">No companies match.</td></tr>
            @endforelse
        </x-table>
        <div class="mt-4">{{ $companies->links() }}</div>
    </div>
</div>
