<div>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Source registry</h2>
            <x-primary-button wire:click="create">Register source</x-primary-button>
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <x-flash />
        <p class="text-sm text-gray-600">Automated discovery workers only use sources that are <strong>approved and enabled</strong>. Before approving one, review its terms of use and robots.txt. LinkedIn and Google Maps can't be added as automated sources.</p>

        @if ($showForm)
            <x-card :title="$editingId ? 'Edit source' : 'Register source'">
                <form wire:submit="save" class="grid gap-4 md:grid-cols-3">
                    <div><x-input-label value="Name" /><x-text-input wire:model="form.name" class="mt-1 w-full" /><x-input-error :messages="$errors->get('form.name')" /></div>
                    <div><x-input-label value="Domain" /><x-text-input wire:model="form.domain" class="mt-1 w-full" placeholder="directory.example.org" /><x-input-error :messages="$errors->get('form.domain')" /></div>
                    <div><x-input-label value="Type" /><x-select wire:model="form.type" :options="$types" class="mt-1 w-full" /></div>
                    <div><x-input-label value="Country (blank = global)" /><x-select wire:model="form.country_code" :options="$countries" placeholder="Global" class="mt-1 w-full" /></div>
                    <div class="md:col-span-2"><x-input-label value="Terms-of-use URL" /><x-text-input wire:model="form.terms_url" class="mt-1 w-full" /><x-input-error :messages="$errors->get('form.terms_url')" /></div>
                    <div><x-input-label value="robots.txt review" /><x-select wire:model="form.robots_status" :options="$robots" class="mt-1 w-full" /></div>
                    <div><x-input-label value="Crawl delay (seconds)" /><x-text-input type="number" wire:model="form.crawl_delay_seconds" class="mt-1 w-full" /></div>
                    <div><x-input-label value="Max pages per day" /><x-text-input type="number" wire:model="form.max_pages_per_day" class="mt-1 w-full" /></div>
                    <div>
                        <x-input-label value="Discovery adapter" />
                        <x-select wire:model="form.adapter" :options="$adapters" placeholder="None (manual / CSV only)" class="mt-1 w-full" />
                        <x-input-error :messages="$errors->get('form.adapter')" class="mt-1" />
                    </div>
                    <div class="md:col-span-2">
                        <x-input-label value="Adapter configuration (JSON)" />
                        <textarea wire:model="form.config" rows="4" class="mt-1 w-full border-gray-300 rounded-md shadow-sm font-mono text-xs" placeholder='{"start_urls": ["https://directory.example/members?page=1"], "item_xpath": "//div[@class=&quot;member&quot;]", "fields": {"name": ".//h3", "website": ".//a/@href"}, "next_xpath": "//a[@rel=&quot;next&quot;]/@href"}'></textarea>
                        <p class="mt-1 text-xs text-gray-500">Directory adapter: start_urls ({city} and {keyword} placeholders allowed), item_xpath, fields, next_xpath. Without selectors it reads schema.org JSON-LD. Changing the adapter or configuration sends an approved source back for review.</p>
                        <x-input-error :messages="$errors->get('form.config')" class="mt-1" />
                    </div>
                    <div class="md:col-span-3"><x-input-label value="Review notes" /><textarea wire:model="form.review_notes" rows="2" class="mt-1 w-full border-gray-300 rounded-md shadow-sm text-sm"></textarea></div>
                    <div class="md:col-span-3 flex justify-end gap-2">
                        <x-secondary-button wire:click="$set('showForm', false)">Cancel</x-secondary-button>
                        <x-primary-button>Save</x-primary-button>
                    </div>
                </form>
            </x-card>
        @endif

        <x-table>
            <x-slot name="head">
                <tr><th class="px-4 py-3">Source</th><th class="px-4 py-3">Type</th><th class="px-4 py-3">Permission</th><th class="px-4 py-3">robots.txt</th><th class="px-4 py-3">Limits</th><th class="px-4 py-3">Last review</th><th class="px-4 py-3">Enabled</th><th class="px-4 py-3"></th></tr>
            </x-slot>
            @foreach ($sources as $s)
                <tr wire:key="src-{{ $s->id }}">
                    <td class="px-4 py-3">
                        <div class="font-medium">{{ $s->name }} @if ($s->is_system)<x-badge>built-in</x-badge>@endif</div>
                        <div class="text-xs text-gray-500">{{ $s->domain }} {{ $s->country_code ? '· '.$s->country_code : '' }}</div>
                        @if ($s->terms_url)<a href="{{ $s->terms_url }}" target="_blank" rel="noopener noreferrer" class="text-xs text-indigo-600 hover:underline">Terms</a>@endif
                    </td>
                    <td class="px-4 py-3">{{ $s->type->label() }}</td>
                    <td class="px-4 py-3"><x-badge :color="$s->permission_status->color()">{{ $s->permission_status->label() }}</x-badge></td>
                    <td class="px-4 py-3">{{ $s->robots_status->label() }}</td>
                    <td class="px-4 py-3 text-xs text-gray-600">{{ $s->crawl_delay_seconds }}s delay<br>{{ number_format($s->max_pages_per_day) }}/day</td>
                    <td class="px-4 py-3 text-xs">
                        {{ $s->last_reviewed_at?->format('Y-m-d') ?? 'Never' }}
                        @if ($s->last_reviewed_at && $s->last_reviewed_at->lt(now()->subDays($reviewAge)) && ! $s->is_system)<x-badge color="amber">review due</x-badge>@endif
                        <div class="text-gray-500">{{ $s->reviewer?->name }}</div>
                    </td>
                    <td class="px-4 py-3">
                        <button wire:click="toggle({{ $s->id }})" @disabled($s->is_system) class="relative inline-flex h-5 w-9 items-center rounded-full {{ $s->is_enabled ? 'bg-green-500' : 'bg-gray-300' }}">
                            <span class="inline-block h-4 w-4 transform rounded-full bg-white transition {{ $s->is_enabled ? 'translate-x-4' : 'translate-x-1' }}"></span>
                        </button>
                    </td>
                    <td class="px-4 py-3 text-right whitespace-nowrap space-x-2 text-sm">
                        @unless ($s->is_system)
                            @can('approve', $s)
                                @if ($s->permission_status->value !== 'approved')<button wire:click="review({{ $s->id }}, 'approved')" class="text-green-700 hover:underline">Approve</button>@endif
                                @if ($s->permission_status->value !== 'rejected')<button wire:click="review({{ $s->id }}, 'rejected')" class="text-red-700 hover:underline">Reject</button>@endif
                            @endcan
                            <button wire:click="edit({{ $s->id }})" class="text-gray-600 hover:underline">Edit</button>
                            <button wire:click="delete({{ $s->id }})" wire:confirm="Delete source {{ $s->name }}?" class="text-red-600 hover:underline">Delete</button>
                        @endunless
                    </td>
                </tr>
            @endforeach
        </x-table>
    </div>
</div>
