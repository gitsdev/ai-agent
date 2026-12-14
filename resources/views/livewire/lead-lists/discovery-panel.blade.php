<div @if ($autoRun && $job?->status === App\Enums\DiscoveryJobStatus::Running) wire:poll.5s="runBatch" @elseif ($job?->isActive()) wire:poll.30s @endif>
    <x-card title="Automated discovery">
        <x-slot name="actions">
            @if ($canRun)
                <div class="flex flex-wrap items-center gap-2">
                    @if (! $job || ! $job->isActive())
                        @if ($leadList->status->value === 'active')
                            <x-primary-button wire:click="start" wire:loading.attr="disabled">{{ $job ? 'Run discovery again' : 'Start discovery' }}</x-primary-button>
                        @else
                            <span class="text-xs text-gray-500">Activate the list to run discovery.</span>
                        @endif
                    @elseif ($job->status === App\Enums\DiscoveryJobStatus::Running)
                        <x-secondary-button wire:click="runBatch" wire:loading.attr="disabled" wire:target="runBatch">
                            <span wire:loading.remove wire:target="runBatch">Run next batch</span>
                            <span wire:loading wire:target="runBatch">Working… (up to {{ config('guild.processing.manual_tick_seconds') }} s)</span>
                        </x-secondary-button>
                        <label class="flex items-center gap-1 text-sm text-gray-600">
                            <input type="checkbox" wire:model.live="autoRun" class="rounded border-gray-300 text-indigo-600"> Keep processing while this page is open
                        </label>
                        <x-secondary-button wire:click="control('pause')">Pause</x-secondary-button>
                        <x-danger-button wire:click="control('cancel')" wire:confirm="Cancel discovery? Queued tasks will be skipped.">Cancel</x-danger-button>
                    @else
                        <x-secondary-button wire:click="control('resume')">Resume</x-secondary-button>
                        <x-danger-button wire:click="control('cancel')" wire:confirm="Cancel discovery? Queued tasks will be skipped.">Cancel</x-danger-button>
                    @endif
                </div>
            @endif
        </x-slot>

        @if ($notice)<p class="mb-3 rounded bg-indigo-50 px-3 py-2 text-sm text-indigo-800">{{ $notice }}</p>@endif

        @if (! $job)
            <p class="text-sm text-gray-600">Discovery searches the approved, enabled sources in the <a href="{{ route('sources.index') }}" class="text-indigo-600 hover:underline" wire:navigate>Source Registry</a> for businesses matching this list's criteria, plus any source URLs on the list. It runs in small batches: the server cron advances it every 15 minutes, or you can run a batch now.</p>
        @else
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <x-badge :color="$job->status->color()">{{ $job->status->label() }}</x-badge>
                <span class="text-gray-600">Job #{{ $job->id }} started {{ $job->created_at->diffForHumans() }}</span>
                @if ($job->last_activity_at)<span class="text-gray-500">· last activity {{ $job->last_activity_at->diffForHumans() }}</span>@endif
                @if ($job->isActive() && $pending && $nextTaskAt && \Illuminate\Support\Carbon::parse($nextTaskAt)->isFuture())
                    <span class="text-gray-500">· next task waits for rate limits until {{ \Illuminate\Support\Carbon::parse($nextTaskAt)->format('H:i') }}</span>
                @endif
            </div>

            <div class="mt-3 h-2 w-full overflow-hidden rounded bg-gray-100" role="progressbar" aria-valuenow="{{ $job->progressPercent() }}" aria-valuemin="0" aria-valuemax="100">
                <div class="h-2 bg-indigo-500 transition-all" style="width: {{ $job->progressPercent() }}%"></div>
            </div>
            <dl class="mt-3 grid grid-cols-2 gap-3 text-sm md:grid-cols-6">
                @foreach ([
                    'Tasks done' => $job->completed_tasks.' / '.$job->total_tasks,
                    'Pending' => $pending,
                    'Failed' => $job->failed_tasks,
                    'New companies' => $job->companies_created,
                    'Already known' => $job->companies_matched,
                    'Contacts' => $job->contacts_created,
                ] as $label => $value)
                    <div><dt class="text-xs uppercase text-gray-500">{{ $label }}</dt><dd class="font-semibold tabular-nums">{{ $value }}</dd></div>
                @endforeach
            </dl>
            @if ($lastBatch)<p class="mt-2 text-xs text-gray-500">{{ $lastBatch }}</p>@endif

            @if ($job->last_error)
                <p class="mt-3 rounded bg-red-50 px-3 py-2 text-sm text-red-800">{{ $job->last_error }}</p>
            @endif
            @if ($job->notes)
                <ul class="mt-3 list-disc pl-5 text-sm text-amber-800">
                    @foreach ($job->notes as $note)<li>{{ $note }}</li>@endforeach
                </ul>
            @endif

            @if ($sources->isNotEmpty())
                <div class="mt-4">
                    <h4 class="text-xs font-semibold uppercase text-gray-500">Sources</h4>
                    <ul class="mt-1 text-sm">
                        @foreach ($sources as $name => $rows)
                            <li>{{ $name }}: @foreach ($rows as $r)<span class="mr-2 text-gray-600">{{ $r->n }} {{ $r->status }}</span>@endforeach</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($results->isNotEmpty())
                <div class="mt-4">
                    <h4 class="text-xs font-semibold uppercase text-gray-500">Latest results</h4>
                    <ul class="mt-1 divide-y divide-gray-100 text-sm">
                        @foreach ($results as $r)
                            <li class="flex items-center justify-between gap-3 py-1.5" wire:key="dr-{{ $r->id }}">
                                <span class="truncate">
                                    @if ($r->company)
                                        <a href="{{ route('companies.show', $r->company) }}" wire:navigate class="text-indigo-700 hover:underline">{{ $r->company->name }}</a>
                                    @else {{ $r->name ?? '—' }} @endif
                                    @if ($r->message)<span class="text-xs text-gray-500"> · {{ $r->message }}</span>@endif
                                </span>
                                <x-badge :color="match ($r->outcome) { 'created' => 'green', 'matched' => 'blue', 'failed' => 'red', default => 'gray' }">{{ $r->outcome }}</x-badge>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($sources->flatten(1)->contains('adapter', 'overpass'))
                <p class="mt-4 text-xs text-gray-500">Contains information from <a href="https://www.openstreetmap.org/copyright" class="underline" target="_blank" rel="noopener">OpenStreetMap</a> contributors, available under the Open Database License (ODbL).</p>
            @endif
        @endif
    </x-card>
</div>
