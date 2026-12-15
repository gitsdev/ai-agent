<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Dashboard') }}</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <p class="text-sm text-gray-600">
                Welcome, {{ auth()->user()->name }}.
                Your role: <span class="font-medium">{{ auth()->user()->getRoleNames()->implode(', ') ?: 'none assigned' }}</span>
            </p>

            <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                @foreach (app(App\Services\Reporting\DashboardStats::class)->tiles() as $label => $value)
                    <div class="bg-white shadow-sm sm:rounded-lg p-4">
                        <div class="text-xs uppercase tracking-wide text-gray-500">{{ $label }}</div>
                        @if ($value === null)
                            <div class="mt-1 text-2xl font-semibold text-gray-300" title="Available in a later phase">n/a</div>
                        @elseif (is_string($value))
                            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $value }}</div>
                        @else
                            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($value) }}</div>
                        @endif
                    </div>
                @endforeach
            </div>

            <div class="flex flex-wrap gap-3">
                <a href="{{ route('lead-lists.create') }}" wire:navigate><x-primary-button>New lead list</x-primary-button></a>
                <a href="{{ route('imports.create') }}" wire:navigate><x-secondary-button>Import CSV</x-secondary-button></a>
                <a href="{{ route('companies.create') }}" wire:navigate><x-secondary-button>Add company</x-secondary-button></a>
            </div>
        </div>
    </div>
</x-app-layout>
