<div @if (! $import->isFinished()) wire:poll.2s="processChunk" @endif>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Import: {{ $import->original_filename }}</h2></x-slot>

    <div class="py-6 max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <x-card>
            <div class="flex items-center justify-between text-sm">
                <x-badge :color="['pending' => 'gray', 'processing' => 'blue', 'completed' => 'green', 'failed' => 'red'][$import->status->value]">{{ $import->status->label() }}</x-badge>
                <span class="tabular-nums">{{ number_format($import->processed_rows) }} / {{ number_format($import->total_rows) }} rows</span>
            </div>
            <div class="mt-3 h-2 w-full rounded bg-gray-100"><div class="h-2 rounded bg-indigo-500 transition-all" style="width: {{ $import->progressPercent() }}%"></div></div>
            @unless ($import->isFinished())
                <p class="mt-2 text-xs text-gray-500">Processing continues in short batches while this page is open. If you close it, the scheduled job finishes the rest.</p>
            @endunless

            <dl class="mt-5 grid grid-cols-2 md:grid-cols-4 gap-4 text-center">
                @foreach (['New companies' => $import->companies_created, 'Matched existing' => $import->companies_matched, 'New contacts' => $import->contacts_created, 'Failed rows' => $import->failed_rows] as $label => $n)
                    <div><dt class="text-xs uppercase text-gray-500">{{ $label }}</dt><dd class="text-2xl font-semibold tabular-nums">{{ number_format($n) }}</dd></div>
                @endforeach
            </dl>
            @if ($import->leadList)
                <p class="mt-4 text-sm">Added to <a href="{{ route('lead-lists.show', $import->lead_list_id) }}" wire:navigate class="text-indigo-700 hover:underline">{{ $import->leadList->name }}</a>.</p>
            @endif
        </x-card>

        @if ($import->errors)
            <x-card title="Row errors (first {{ count($import->errors) }})">
                <ul class="text-sm space-y-1">
                    @foreach ($import->errors as $err)
                        <li><span class="text-gray-500">Row {{ $err['row'] ?? '—' }}:</span> {{ $err['message'] }}</li>
                    @endforeach
                </ul>
            </x-card>
        @endif
    </div>
</div>
