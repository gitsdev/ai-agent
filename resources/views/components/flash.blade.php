@foreach (['success' => 'bg-green-50 text-green-800 border-green-200', 'warning' => 'bg-amber-50 text-amber-800 border-amber-200', 'error' => 'bg-red-50 text-red-800 border-red-200'] as $key => $cls)
    @if (session($key))
        <div class="mb-4 rounded border px-4 py-3 text-sm {{ $cls }}">{{ session($key) }}</div>
    @endif
@endforeach
