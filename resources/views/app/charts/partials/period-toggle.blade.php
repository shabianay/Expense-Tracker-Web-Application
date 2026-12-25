{{-- Pilihan laporan bulanan / tahunan. Butuh: $active ('monthly'|'yearly'), $monthlyUrl, $yearlyUrl --}}
<div class="px-5 pt-4">
    <div class="flex bg-gray-200/70 rounded-xl p-1 text-sm font-semibold">
        <a href="{{ $monthlyUrl }}"
            class="flex-1 text-center py-2 rounded-lg transition-colors {{ $active === 'monthly' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500 hover:text-gray-700' }}"
            @if ($active === 'monthly') aria-current="page" @endif>Monthly</a>
        <a href="{{ $yearlyUrl }}"
            class="flex-1 text-center py-2 rounded-lg transition-colors {{ $active === 'yearly' ? 'bg-white text-blue-600 shadow-sm' : 'text-gray-500 hover:text-gray-700' }}"
            @if ($active === 'yearly') aria-current="page" @endif>Yearly</a>
    </div>
</div>
