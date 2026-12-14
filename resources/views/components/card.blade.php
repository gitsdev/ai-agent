@props(['title' => null])
<div {{ $attributes->merge(['class' => 'bg-white shadow-sm sm:rounded-lg']) }}>
    @if ($title)
        <div class="px-5 py-3 border-b border-gray-100 flex items-center justify-between">
            <h3 class="font-semibold text-gray-800">{{ $title }}</h3>
            {{ $actions ?? '' }}
        </div>
    @endif
    <div class="p-5">{{ $slot }}</div>
</div>
