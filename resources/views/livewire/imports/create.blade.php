<div>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Import CSV</h2></x-slot>

    <div class="py-6 max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (! $import)
            <x-card title="1. Upload a file">
                <form wire:submit="upload" class="space-y-4">
                    <input type="file" wire:model="file" accept=".csv,text/csv" class="block w-full text-sm">
                    <div wire:loading wire:target="file" class="text-sm text-gray-500">Uploading…</div>
                    <x-input-error :messages="$errors->get('file')" />
                    <p class="text-xs text-gray-500">CSV with a header row, up to 10 MB and 20,000 rows. Columns are matched automatically and you can change them in the next step. Duplicate companies are merged into existing records.</p>
                    <x-primary-button wire:loading.attr="disabled">Continue</x-primary-button>
                </form>
            </x-card>
        @else
            <x-card title="2. Map columns: {{ $import->original_filename }} ({{ number_format($import->total_rows) }} rows)">
                <form wire:submit="start" class="space-y-5">
                    <div class="grid gap-3 md:grid-cols-2">
                        @foreach ($fieldLabels as $field => $label)
                            <div class="flex items-center gap-2">
                                <label class="w-48 text-sm text-gray-700 {{ $field === 'company.name' ? 'font-semibold' : '' }}">{{ $label }}</label>
                                <x-select wire:model="mapping.{{ $field }}" :options="$columns" placeholder="Not imported" class="flex-1" />
                            </div>
                        @endforeach
                    </div>
                    <x-input-error :messages="$errors->get('mapping')" />

                    <div class="grid gap-4 md:grid-cols-2 border-t pt-4">
                        <div><x-input-label value="Add companies to lead list (optional)" /><x-select wire:model="leadListId" :options="$lists" placeholder="Don't add to a list" class="mt-1 w-full" /></div>
                        <div><x-input-label value="Default country (when the row has none)" /><x-select wire:model="defaultCountry" :options="$countries" placeholder="None" class="mt-1 w-full" /></div>
                        <div>
                            <x-input-label value="Emails in this file are" />
                            <x-select wire:model="emailClassification" :options="['published' => 'Published (taken from public sources)', 'inferred' => 'Inferred (guessed, not confirmed)', 'unknown' => 'Unknown origin']" class="mt-1 w-full" />
                        </div>
                        <div><x-input-label value="Source note (optional)" /><x-text-input wire:model="sourceNote" class="mt-1 w-full" placeholder="e.g. Trade show exhibitor list 2026" /></div>
                    </div>
                    <label class="flex items-start gap-2 text-sm">
                        <input type="checkbox" wire:model="confirmLawful" class="mt-1 rounded border-gray-300 text-indigo-600">
                        <span>I confirm this data comes from a source Guild may lawfully use. It isn't scraped from LinkedIn or Google Maps, and it isn't from a list we don't have rights to.</span>
                    </label>
                    <x-input-error :messages="$errors->get('confirmLawful')" />
                    <x-primary-button>Start import</x-primary-button>
                </form>
            </x-card>
        @endif
    </div>
</div>
