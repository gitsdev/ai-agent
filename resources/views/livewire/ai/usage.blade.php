<div>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">AI usage</h2>
            @can('ai.budget.manage')
                <a href="{{ route('ai.settings') }}" wire:navigate><x-secondary-button>AI settings</x-secondary-button></a>
            @endcan
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @php
            $statusColor = ['available' => 'green', 'near_limit' => 'amber', 'exhausted' => 'red'][$budget['status']];
            $statusLabel = ['available' => 'Available', 'near_limit' => 'Near limit', 'exhausted' => 'Exhausted'][$budget['status']];
            $usedPct = $budget['limit'] > 0 ? min(100, ($budget['spent'] + $budget['reserved']) / $budget['limit'] * 100) : 100;
        @endphp

        <x-card title="Claude budget today (UTC {{ now('UTC')->toDateString() }})">
            <div class="grid grid-cols-2 md:grid-cols-5 gap-4">
                <div><div class="text-xs uppercase text-gray-500">Daily budget</div><div class="text-2xl font-semibold tabular-nums">${{ number_format($budget['limit'], 2) }}</div></div>
                <div><div class="text-xs uppercase text-gray-500">Used today</div><div class="text-2xl font-semibold tabular-nums">${{ number_format($budget['spent'], 4) }}</div></div>
                <div><div class="text-xs uppercase text-gray-500">Reserved (in flight)</div><div class="text-2xl font-semibold tabular-nums">${{ number_format($budget['reserved'], 4) }}</div></div>
                <div><div class="text-xs uppercase text-gray-500">Remaining</div><div class="text-2xl font-semibold tabular-nums">${{ number_format($budget['remaining'], 4) }}</div></div>
                <div><div class="text-xs uppercase text-gray-500">Status</div><div class="mt-2"><x-badge :color="$statusColor">{{ $statusLabel }}</x-badge></div></div>
            </div>
            <div class="mt-4 h-2 rounded bg-gray-100 overflow-hidden" role="img" aria-label="{{ round($usedPct) }}% of today's Claude budget used">
                <div class="h-2 {{ $budget['status'] === 'available' ? 'bg-green-500' : ($budget['status'] === 'near_limit' ? 'bg-amber-500' : 'bg-red-500') }}" style="width: {{ $usedPct }}%"></div>
            </div>
            <p class="mt-2 text-xs text-gray-500">Each Claude request reserves its worst-case cost first; if that does not fit, the task uses Gemini (or waits for the reset at 00:00 UTC when Gemini fallback is off).</p>
        </x-card>

        <div class="flex items-center gap-2 text-sm">
            <span class="text-gray-600">Period:</span>
            @foreach ([1 => 'Today', 7 => '7 days', 30 => '30 days', 90 => '90 days'] as $d => $label)
                <button wire:click="$set('days', {{ $d }})" class="rounded px-2 py-1 {{ $days === $d ? 'bg-indigo-600 text-white' : 'bg-white border text-gray-700' }}">{{ $label }}</button>
            @endforeach
        </div>

        <div class="grid md:grid-cols-2 gap-6">
            @foreach (['gemini' => 'Gemini', 'claude' => 'Claude'] as $key => $name)
                @php $p = $byProvider[$key] ?? null; @endphp
                <x-card :title="$name">
                    <dl class="grid grid-cols-2 gap-3 text-sm">
                        <div><dt class="text-gray-500">Requests</dt><dd class="text-xl font-semibold tabular-nums">{{ number_format($p->requests ?? 0) }}</dd></div>
                        <div><dt class="text-gray-500">Share of workload</dt><dd class="text-xl font-semibold tabular-nums">{{ round(($p->requests ?? 0) / $total * 100) }}%</dd></div>
                        <div><dt class="text-gray-500">Input tokens</dt><dd class="tabular-nums">{{ number_format($p->input_tokens ?? 0) }}</dd></div>
                        <div><dt class="text-gray-500">Output tokens</dt><dd class="tabular-nums">{{ number_format($p->output_tokens ?? 0) }}</dd></div>
                        <div><dt class="text-gray-500">{{ $key === 'gemini' ? 'Estimated cost' : 'Cost' }}</dt><dd class="tabular-nums">${{ number_format($p->cost ?? 0, 4) }}</dd></div>
                        <div><dt class="text-gray-500">Success rate · avg latency</dt><dd class="tabular-nums">{{ $p && $p->requests ? round($p->ok / $p->requests * 100) : 0 }}% · {{ $p && $p->latency ? number_format($p->latency / 1000, 1).'s' : '—' }}</dd></div>
                    </dl>
                </x-card>
            @endforeach
        </div>

        <x-card title="Requests per day (last 30 days)">
            @if ($trend->isEmpty())
                <p class="text-sm text-gray-500">No AI requests yet.</p>
            @else
                <div class="flex items-end gap-1 h-32" role="img" aria-label="Daily AI requests by provider">
                    @foreach ($trend as $day => $t)
                        <div class="flex-1 flex flex-col justify-end min-w-[6px]" title="{{ $day }}: {{ $t['gemini'] }} Gemini, {{ $t['claude'] }} Claude, ${{ number_format($t['cost'], 4) }}">
                            <div class="bg-indigo-600 rounded-t-sm" style="height: {{ $t['claude'] / $maxDay * 100 }}%"></div>
                            <div class="bg-sky-300 {{ $t['claude'] ? '' : 'rounded-t-sm' }}" style="height: {{ $t['gemini'] / $maxDay * 100 }}%"></div>
                        </div>
                    @endforeach
                </div>
                <div class="mt-2 flex gap-4 text-xs text-gray-600">
                    <span class="flex items-center gap-1"><span class="inline-block w-3 h-3 bg-sky-300 rounded-sm"></span>Gemini</span>
                    <span class="flex items-center gap-1"><span class="inline-block w-3 h-3 bg-indigo-600 rounded-sm"></span>Claude</span>
                    <span class="ml-auto">{{ $trend->keys()->first() }} – {{ $trend->keys()->last() }}</span>
                </div>
            @endif
        </x-card>

        <div class="grid md:grid-cols-2 gap-6">
            <x-card title="By task">
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-gray-500"><th class="py-1">Task</th><th>Provider</th><th class="text-right">Requests</th><th class="text-right">Cost</th></tr></thead>
                    <tbody>
                        @forelse ($byTask as $row)
                            <tr class="border-t"><td class="py-1">{{ \App\Enums\AiTaskType::tryFrom($row->task_type)?->label() ?? $row->task_type }}</td><td>{{ ucfirst($row->provider) }}</td><td class="text-right tabular-nums">{{ $row->n }}</td><td class="text-right tabular-nums">${{ number_format($row->cost, 4) }}</td></tr>
                        @empty
                            <tr><td colspan="4" class="py-2 text-gray-500">No requests in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </x-card>
            <x-card title="AI task queue">
                <div class="flex flex-wrap gap-2">
                    @foreach ($statuses as $st)
                        <x-badge :color="$st->color()">{{ str_replace('_', ' ', $st->value) }}: {{ $queue[$st->value] ?? 0 }}</x-badge>
                    @endforeach
                </div>
                <h4 class="mt-4 text-sm font-medium text-gray-700">Claude, recent days</h4>
                <table class="w-full text-sm mt-1">
                    <thead><tr class="text-left text-gray-500"><th class="py-1">Day (UTC)</th><th class="text-right">Limit</th><th class="text-right">Spent</th></tr></thead>
                    <tbody>
                        @foreach ($claudeDays as $d)
                            <tr class="border-t"><td class="py-1">{{ \Illuminate\Support\Carbon::parse($d->budget_date)->toDateString() }}</td><td class="text-right tabular-nums">${{ number_format($d->limit_usd, 2) }}</td><td class="text-right tabular-nums">${{ number_format($d->spent_usd, 4) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </x-card>
        </div>

        <x-card title="Fallbacks, rejections and errors">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-1">When</th><th>Provider</th><th>Task</th><th>Status</th><th>Fallback reason</th><th>Detail</th></tr></thead>
                <tbody>
                    @forelse ($events as $e)
                        <tr class="border-t align-top">
                            <td class="py-1 whitespace-nowrap">{{ $e->created_at->diffForHumans() }}</td>
                            <td>{{ ucfirst($e->provider) }}</td>
                            <td>{{ \App\Enums\AiTaskType::tryFrom($e->task_type)?->label() ?? $e->task_type }}</td>
                            <td><x-badge :color="$e->status === 'success' ? 'green' : ($e->status === 'budget_rejected' ? 'amber' : 'red')">{{ str_replace('_', ' ', $e->status) }}</x-badge></td>
                            <td>{{ $e->fallback_reason ? str_replace('_', ' ', $e->fallback_reason) : '' }}</td>
                            <td class="text-xs text-gray-600">{{ \Illuminate\Support\Str::limit($e->error, 140) }}@if ($e->status === 'budget_rejected') estimate ${{ number_format($e->estimated_usd, 4) }}@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-2 text-gray-500">Nothing to report.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </x-card>
    </div>
</div>
