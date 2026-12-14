<div>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Lead lists</h2>
            @can('create', App\Models\LeadList::class)
                <a href="{{ route('lead-lists.create') }}" wire:navigate><x-primary-button>New lead list</x-primary-button></a>
            @endcan
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8">
        <x-flash />
        <div class="mb-4 flex flex-wrap gap-3">
            <x-text-input wire:model.live.debounce.300ms="search" placeholder="Search lists…" class="w-64 text-sm" />
            <x-select wire:model.live="status" :options="$statuses" placeholder="All statuses" />
        </div>

        <x-table>
            <x-slot name="head">
                <tr>
                    <th class="px-4 py-3">Name</th>
                    <th class="px-4 py-3">Location</th>
                    <th class="px-4 py-3">Industry / category</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3 text-right">Companies</th>
                    <th class="px-4 py-3">Updated</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </x-slot>
            @forelse ($lists as $list)
                <tr wire:key="list-{{ $list->id }}">
                    <td class="px-4 py-3">
                        <a href="{{ route('lead-lists.show', $list) }}" wire:navigate class="font-medium text-indigo-700 hover:underline">{{ $list->name }}</a>
                        <div class="text-xs text-gray-500">{{ $list->owner?->name }}</div>
                    </td>
                    <td class="px-4 py-3">{{ $list->criteria?->locationLabel() }}</td>
                    <td class="px-4 py-3">{{ $list->criteria?->industry?->name ?? 'Any' }}<span class="text-gray-400"> / </span>{{ $list->criteria?->category?->name ?? 'Any' }}</td>
                    <td class="px-4 py-3"><x-badge :color="$list->status->color()">{{ $list->status->label() }}</x-badge></td>
                    <td class="px-4 py-3 text-right tabular-nums">{{ number_format($list->included_count) }}<span class="text-gray-400"> / {{ number_format($list->companies_count) }}</span></td>
                    <td class="px-4 py-3 text-gray-500">{{ $list->updated_at->diffForHumans() }}</td>
                    <td class="px-4 py-3 whitespace-nowrap text-right space-x-2">
                        <a href="{{ route('lead-lists.edit', $list) }}" wire:navigate class="text-gray-600 hover:text-gray-900">Edit</a>
                        <button wire:click="duplicate({{ $list->id }})" class="text-gray-600 hover:text-gray-900">Duplicate</button>
                        @foreach (['active' => $list->status->value === 'draft' ? 'Activate' : 'Restart', 'paused' => 'Pause', 'completed' => 'Complete'] as $to => $label)
                            @if ($svc->canTransition($list, App\Enums\LeadListStatus::from($to)))
                                <button wire:click="setStatus({{ $list->id }}, '{{ $to }}')" class="text-indigo-600 hover:text-indigo-900">{{ $label }}</button>
                            @endif
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="px-4 py-10 text-center text-gray-500">No lead lists yet.</td></tr>
            @endforelse
        </x-table>
        <div class="mt-4">{{ $lists->links() }}</div>
    </div>
</div>
