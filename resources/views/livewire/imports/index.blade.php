<div>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">CSV imports</h2>
            <a href="{{ route('imports.create') }}" wire:navigate><x-primary-button>Import CSV</x-primary-button></a>
        </div>
    </x-slot>
    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8">
        <x-table>
            <x-slot name="head"><tr><th class="px-4 py-3">File</th><th class="px-4 py-3">List</th><th class="px-4 py-3">Status</th><th class="px-4 py-3 text-right">Rows</th><th class="px-4 py-3 text-right">New / matched</th><th class="px-4 py-3 text-right">Failed</th><th class="px-4 py-3">By</th><th class="px-4 py-3">When</th></tr></x-slot>
            @forelse ($imports as $i)
                <tr>
                    <td class="px-4 py-3"><a href="{{ route('imports.show', $i) }}" wire:navigate class="text-indigo-700 hover:underline">{{ $i->original_filename }}</a></td>
                    <td class="px-4 py-3">{{ $i->leadList?->name ?? '—' }}</td>
                    <td class="px-4 py-3"><x-badge :color="['pending' => 'gray', 'processing' => 'blue', 'completed' => 'green', 'failed' => 'red'][$i->status->value]">{{ $i->status->label() }}</x-badge></td>
                    <td class="px-4 py-3 text-right tabular-nums">{{ number_format($i->processed_rows) }} / {{ number_format($i->total_rows) }}</td>
                    <td class="px-4 py-3 text-right tabular-nums">{{ $i->companies_created }} / {{ $i->companies_matched }}</td>
                    <td class="px-4 py-3 text-right tabular-nums">{{ $i->failed_rows }}</td>
                    <td class="px-4 py-3">{{ $i->user?->name }}</td>
                    <td class="px-4 py-3 text-gray-500">{{ $i->created_at->diffForHumans() }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-4 py-10 text-center text-gray-500">No imports yet.</td></tr>
            @endforelse
        </x-table>
        <div class="mt-4">{{ $imports->links() }}</div>
    </div>
</div>
