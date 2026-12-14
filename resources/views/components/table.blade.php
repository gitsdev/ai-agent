<div class="overflow-x-auto bg-white shadow-sm sm:rounded-lg">
    <table {{ $attributes->merge(['class' => 'min-w-full divide-y divide-gray-200 text-sm']) }}>
        <thead class="bg-gray-50 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $head }}</thead>
        <tbody class="divide-y divide-gray-100">{{ $slot }}</tbody>
    </table>
</div>
