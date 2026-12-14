<div>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $contact->full_name }}
            <span class="text-base font-normal text-gray-500">at <a href="{{ route('companies.show', $contact->company) }}" wire:navigate class="text-indigo-600 hover:underline">{{ $contact->company->name }}</a></span>
        </h2>
    </x-slot>

    <div class="py-6 max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <x-flash />
        <form wire:submit="save">
            <x-card title="Contact">
                <div class="grid gap-4 md:grid-cols-2">
                    <div><x-input-label value="Full name" /><x-text-input wire:model="data.full_name" class="mt-1 w-full" /><x-input-error :messages="$errors->get('data.full_name')" /></div>
                    <div><x-input-label value="Job title" /><x-text-input wire:model="data.job_title" class="mt-1 w-full" /></div>
                    <div><x-input-label value="Contact role" /><x-select wire:model="data.contact_role" :options="$roles" class="mt-1 w-full" /></div>
                    <div><x-input-label value="Status" /><x-select wire:model="data.status" :options="$statuses" class="mt-1 w-full" /></div>
                    <div><x-input-label value="Phone" /><x-text-input wire:model="data.phone" class="mt-1 w-full" /></div>
                    <div><x-input-label value="LinkedIn URL (manual entry only)" /><x-text-input wire:model="data.linkedin_url" class="mt-1 w-full" /><x-input-error :messages="$errors->get('data.linkedin_url')" /></div>
                </div>
                <div class="mt-4 flex justify-end"><x-primary-button>Save</x-primary-button></div>
            </x-card>
        </form>

        <x-card title="Emails">
            @forelse ($emails as $e)
                @include('livewire.companies.partials.email-row', ['e' => $e])
            @empty
                <p class="text-sm text-gray-500">No email yet.</p>
            @endforelse
            <form wire:submit="addEmail" class="mt-3 flex gap-2">
                <x-text-input wire:model="newEmail" placeholder="name@company.com" class="flex-1 text-sm" />
                <x-select wire:model="newEmailClassification" :options="$classifications" />
                <x-secondary-button type="submit">Add</x-secondary-button>
            </form>
            <x-input-error :messages="$errors->get('newEmail')" class="mt-1" />
            <p class="mt-3 text-xs text-gray-500">Inferred = guessed from the company's email pattern and not confirmed. An email only becomes Verified when you mark it verified after a permitted check, and that step is logged.</p>
        </x-card>
    </div>
</div>
