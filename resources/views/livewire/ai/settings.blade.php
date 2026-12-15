<div>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">AI settings</h2>
            <a href="{{ route('ai.usage') }}" wire:navigate><x-secondary-button>AI usage</x-secondary-button></a>
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <x-flash />

        <x-card title="Claude budget and automation">
            <form wire:submit="saveBudget" class="grid gap-4 md:grid-cols-4 items-end">
                <div>
                    <x-input-label value="Claude daily budget (USD, resets 00:00 UTC)" />
                    <x-text-input type="number" step="0.01" min="0" wire:model="dailyLimit" class="mt-1 w-full" />
                    <x-input-error :messages="$errors->get('dailyLimit')" />
                </div>
                <div>
                    <x-input-label value="Service promoted (contact ranking)" />
                    <select wire:model="relevanceService" class="mt-1 w-full border-gray-300 rounded-md shadow-sm text-sm">
                        @foreach ($services as $s)<option value="{{ $s }}">{{ str_replace('_', ' ', ucfirst($s)) }}</option>@endforeach
                    </select>
                </div>
                <label class="flex items-center gap-2 text-sm md:col-span-1">
                    <input type="checkbox" wire:model="autoQualify" class="rounded border-gray-300">
                    Qualify new leads automatically after website analysis
                </label>
                <div class="flex justify-end"><x-primary-button>Save</x-primary-button></div>
            </form>
            <p class="mt-3 text-xs text-gray-500">Changes to the budget are recorded in the audit log. A lower limit takes effect for requests not yet reserved.</p>
        </x-card>

        <x-card title="Providers">
            <form wire:submit="saveProviders" class="space-y-4">
                <div class="grid md:grid-cols-2 gap-6">
                    @foreach (['gemini' => 'Gemini (routine work)', 'claude' => 'Claude (escalations)'] as $key => $name)
                        @php $cfg = $configs[$key]; @endphp
                        <div class="border rounded-md p-4 space-y-3">
                            <div class="flex items-center justify-between">
                                <h4 class="font-medium">{{ $name }}</h4>
                                @if ($keys[$key])
                                    <x-badge color="green">API key set</x-badge>
                                @else
                                    <x-badge color="red">No API key in .env ({{ $key === 'claude' ? 'ANTHROPIC_API_KEY' : 'GEMINI_API_KEY' }})</x-badge>
                                @endif
                            </div>
                            <div><x-input-label value="Model" /><x-text-input wire:model="providers.{{ $key }}.model" class="mt-1 w-full font-mono text-sm" /><x-input-error :messages="$errors->get('providers.'.$key.'.model')" /></div>
                            <div class="grid grid-cols-3 gap-3">
                                <div><x-input-label value="Input $ / M tokens" /><x-text-input type="number" step="0.0001" wire:model="providers.{{ $key }}.input_price_per_mtok" class="mt-1 w-full" /></div>
                                <div><x-input-label value="Output $ / M tokens" /><x-text-input type="number" step="0.0001" wire:model="providers.{{ $key }}.output_price_per_mtok" class="mt-1 w-full" /></div>
                                <div><x-input-label value="Requests / minute" /><x-text-input type="number" wire:model="providers.{{ $key }}.requests_per_minute" class="mt-1 w-full" /></div>
                            </div>
                            <div class="flex flex-wrap items-center gap-4 text-sm">
                                <label class="flex items-center gap-2"><input type="checkbox" wire:model="providers.{{ $key }}.is_enabled" class="rounded border-gray-300"> Enabled</label>
                                <label class="flex items-center gap-2"><input type="checkbox" wire:model="providers.{{ $key }}.mark_reviewed" class="rounded border-gray-300"> Prices checked against the provider's price list</label>
                            </div>
                            <p class="text-xs {{ $cfg->pricesStale() ? 'text-amber-700' : 'text-gray-500' }}">
                                Prices last reviewed: {{ $cfg->prices_reviewed_at?->toDateString() ?? 'never' }}.
                                @if ($cfg->pricesStale()) Check the current list price; the Claude budget depends on it. @endif
                            </p>
                        </div>
                    @endforeach
                </div>
                <div class="flex justify-end"><x-primary-button>Save providers</x-primary-button></div>
            </form>
        </x-card>

        <x-card title="Task routing">
            <form wire:submit="saveRouting">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-gray-500">
                                <th class="py-2 pr-3">Task</th><th class="pr-3">Preferred</th><th class="pr-3">Use Claude when lead score ≥</th>
                                <th class="pr-3">Claude allowed</th><th class="pr-3">Gemini fallback</th><th class="pr-3">Max output tokens</th><th>Effort</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($taskTypes as $t)
                                <tr class="border-t" wire:key="task-{{ $t->value }}">
                                    <td class="py-2 pr-3">{{ $t->label() }}</td>
                                    <td class="pr-3"><select wire:model="tasks.{{ $t->value }}.preferred_provider" class="border-gray-300 rounded-md text-sm"><option value="gemini">Gemini</option><option value="claude">Claude</option></select></td>
                                    <td class="pr-3"><x-text-input type="number" min="0" max="100" wire:model="tasks.{{ $t->value }}.escalate_at_score" class="w-24" placeholder="never" /></td>
                                    <td class="pr-3"><input type="checkbox" wire:model="tasks.{{ $t->value }}.allow_claude" class="rounded border-gray-300"></td>
                                    <td class="pr-3"><input type="checkbox" wire:model="tasks.{{ $t->value }}.allow_gemini_fallback" class="rounded border-gray-300"></td>
                                    <td class="pr-3"><x-text-input type="number" wire:model="tasks.{{ $t->value }}.max_tokens" class="w-28" /></td>
                                    <td><select wire:model="tasks.{{ $t->value }}.effort" class="border-gray-300 rounded-md text-sm"><option>low</option><option>medium</option><option>high</option></select></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-input-error :messages="$errors->get('tasks.*')" class="mt-2" />
                <p class="mt-3 text-xs text-gray-500">Claude's max output tokens include its reasoning and set the worst-case cost reserved per request (input + max tokens × price, plus 15%). With Gemini fallback off, Claude tasks wait for the next UTC day when the budget is used up.</p>
                <div class="mt-3 flex justify-end"><x-primary-button>Save routing</x-primary-button></div>
            </form>
        </x-card>

        <x-card title="Lead scoring weights">
            <form wire:submit="saveWeights" class="space-y-3">
                <div class="grid md:grid-cols-3 gap-4">
                    @foreach ($labels as $key => $label)
                        <div><x-input-label :value="$label" /><x-text-input type="number" min="0" max="100" wire:model="weights.{{ $key }}" class="mt-1 w-full" /></div>
                    @endforeach
                </div>
                <x-input-error :messages="$errors->get('weights')" />
                <p class="text-xs text-gray-500">Weights must add up to 100. Saving recalculates every current score without new AI calls. Decision-maker availability and data reliability are computed from the database.</p>
                <div class="flex justify-end"><x-primary-button>Save weights</x-primary-button></div>
            </form>
        </x-card>
    </div>
</div>
