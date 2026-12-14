<div>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800 leading-tight">Contacts</h2></x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8">
        <x-flash />
        <div class="mb-4 flex flex-wrap gap-3">
            <x-text-input wire:model.live.debounce.300ms="search" placeholder="Name or title…" class="w-60 text-sm" />
            <x-select wire:model.live="role" :options="$roles" placeholder="All roles" />
            <x-select wire:model.live="email" :options="$emailOptions" placeholder="Email: any" />
            <x-select wire:model.live="country" :options="$countries" placeholder="All countries" />
        </div>
        <x-table>
            <x-slot name="head">
                <tr><th class="px-4 py-3">Name</th><th class="px-4 py-3">Role</th><th class="px-4 py-3">Company</th><th class="px-4 py-3">Emails</th><th class="px-4 py-3">Status</th></tr>
            </x-slot>
            @forelse ($contacts as $p)
                <tr wire:key="c-{{ $p->id }}">
                    <td class="px-4 py-3"><a href="{{ route('contacts.edit', $p) }}" wire:navigate class="font-medium text-indigo-700 hover:underline">{{ $p->full_name }}</a><div class="text-xs text-gray-500">{{ $p->job_title }}</div></td>
                    <td class="px-4 py-3"><x-badge :color="$p->priority === 1 ? 'green' : 'gray'">P{{ $p->priority }}</x-badge> {{ $p->contact_role->label() }}</td>
                    <td class="px-4 py-3"><a href="{{ route('companies.show', $p->company_id) }}" wire:navigate class="hover:underline">{{ $p->company->name }}</a><div class="text-xs text-gray-500">{{ $p->company->city }} {{ $p->company->country_code }}</div></td>
                    <td class="px-4 py-3 space-y-1">
                        @forelse ($p->emails as $e)
                            <div class="flex items-center gap-2"><span>{{ $e->email }}</span><x-email-badge :classification="$e->classification" /></div>
                        @empty <span class="text-gray-400">—</span> @endforelse
                    </td>
                    <td class="px-4 py-3"><x-badge>{{ $p->status->label() }}</x-badge></td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-4 py-10 text-center text-gray-500">No contacts match.</td></tr>
            @endforelse
        </x-table>
        <div class="mt-4">{{ $contacts->links() }}</div>
    </div>
</div>
