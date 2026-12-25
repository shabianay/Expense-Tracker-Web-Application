{{-- Ringkasan error validasi. Form transaksi dulu tidak menampilkan error sama sekali. --}}
@if ($errors->any())
    <div {{ $attributes->merge(['class' => 'mx-5 mt-4 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700']) }} role="alert">
        <ul class="space-y-1 list-disc list-inside">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
