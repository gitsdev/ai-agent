<div class="mt-1 flex items-center justify-between gap-2 text-sm" wire:key="em-{{ $e->id }}">
    <div class="flex items-center gap-2 min-w-0">
        <span class="truncate">{{ $e->email }}</span>
        <x-email-badge :classification="$e->classification" />
        @if ($e->classification === App\Enums\EmailClassification::Inferred)
            <span class="text-xs text-amber-700">not confirmed</span>
        @endif
    </div>
    <div class="flex gap-2 text-xs whitespace-nowrap">
        @if ($e->classification !== App\Enums\EmailClassification::Verified)
            <button wire:click="verifyEmail({{ $e->id }})" wire:confirm="Confirm you have verified {{ $e->email }} through a permitted process (e.g. the recipient confirmed it)? This is logged." class="text-green-700 hover:underline">Mark verified</button>
        @endif
        <button wire:click="deleteEmail({{ $e->id }})" wire:confirm="Remove {{ $e->email }}?" class="text-red-600 hover:underline">Remove</button>
    </div>
</div>
