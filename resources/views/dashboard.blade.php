<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Dashboard') }}
        </h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <p class="text-sm text-gray-600">
                Welcome, {{ auth()->user()->name }}.
                Your role: <span class="font-medium">{{ auth()->user()->getRoleNames()->implode(', ') ?: 'none assigned' }}</span>
            </p>

            {{-- KPI tiles are populated as modules are delivered (PLAN.md §4.10). --}}
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                @foreach ([
                    'Businesses discovered', 'Decision-makers identified', 'Qualified leads', 'Active lead lists',
                    'Active campaigns', 'Emails delivered', 'Replies received', 'Claude budget today',
                ] as $label)
                    <div class="bg-white shadow-sm sm:rounded-lg p-4">
                        <div class="text-xs uppercase tracking-wide text-gray-500">{{ $label }}</div>
                        <div class="mt-1 text-2xl font-semibold text-gray-300">n/a</div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
</x-app-layout>
