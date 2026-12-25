{{-- Daftar total per kategori dengan bar persentase. Butuh: $categoryBreakdown --}}
@foreach ($categoryBreakdown as $cat)
    <div class="flex items-center gap-3">
        <div class="w-8 h-8 rounded-full flex items-center justify-center text-white text-xs"
            style="background-color: {{ $cat['color'] }}">@include('components.category-icon', ['icon' => $cat['icon'] ?? 'circle'])</div>
        <div class="flex-1">
            <div class="flex justify-between text-sm mb-1">
                <span class="text-gray-700 font-medium">{{ $cat['name'] }}</span>
                <span class="text-gray-500 font-bold">Rp {{ number_format($cat['amount'], 0, ',', '.') }}</span>
            </div>
            <div class="w-full bg-gray-100 rounded-full h-1.5">
                <div class="h-1.5 rounded-full"
                    style="width: {{ $cat['percentage'] }}%; background-color: {{ $cat['color'] }}"></div>
            </div>
        </div>
    </div>
@endforeach
