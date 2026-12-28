@extends('layouts.app')

@php($rupiah = fn ($amount) => 'Rp ' . number_format((float) $amount, 0, ',', '.'))

@section('content')
    <div x-data="notificationRecap()" x-init="refresh()" @visibilitychange.document="refresh()">
        <div class="bg-white border-b border-gray-100 px-5 py-4 flex items-center gap-4">
            <a href="{{ route('dashboard') }}" class="text-gray-600 hover:text-gray-800" aria-label="Kembali">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"
                    stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                </svg>
            </a>
            <h1 class="text-lg font-semibold text-gray-800">Rekap Notifikasi Uang</h1>
        </div>

        <x-form-errors />

        {{-- Status di HP ini --}}
        <section class="mx-5 mt-4 rounded-xl bg-white p-4 shadow-sm text-sm text-gray-600" x-cloak>
            <div x-show="!app">
                <p class="font-semibold text-gray-800">Aktifkan lewat aplikasi Android</p>
                <p class="mt-1">Browser tidak bisa membaca notifikasi. Buka halaman ini di aplikasi Android Expense Tracker
                    versi 1.3.0 atau lebih baru.</p>
            </div>

            <div x-show="app && !connected">
                <p class="font-semibold text-gray-800">Catat transaksi dari notifikasi</p>
                <p class="mt-1">Dengan mengaktifkan ini, aplikasi membaca notifikasi m-banking dan e-wallet di HP ini, juga
                    saat aplikasi ditutup, lalu mengirim yang menyebut nominal uang ke akun Anda untuk dicatat.</p>
                <ul class="mt-2 list-disc list-inside space-y-1">
                    <li>Notifikasi dari aplikasi lain (chat, SMS, email) tidak dikirim.</li>
                    <li>Notifikasi berisi kode OTP tidak dikirim.</li>
                    <li>Nomor rekening disamarkan sebelum disimpan.</li>
                </ul>
                <button type="button" @click="connect()" :disabled="busy"
                    class="mt-3 w-full rounded-xl bg-blue-600 py-3 font-semibold text-white hover:bg-blue-700 disabled:opacity-60">
                    Setuju &amp; aktifkan</button>
            </div>

            <div x-show="connected && !app?.permission">
                <p class="font-semibold text-amber-700">Tinggal satu langkah: izinkan akses notifikasi</p>
                <p class="mt-1">Di pengaturan Android, nyalakan <strong>Expense Tracker</strong>, lalu kembali ke sini.</p>
                <button type="button" @click="window.ETApp.openNotificationSettings()"
                    class="mt-3 w-full rounded-xl bg-blue-600 py-3 font-semibold text-white hover:bg-blue-700">
                    Buka pengaturan</button>
                <details class="mt-3">
                    <summary class="cursor-pointer text-blue-700">Tombolnya abu-abu atau "Setelan dibatasi"?</summary>
                    <p class="mt-1">Android 13 ke atas membatasi aplikasi yang dipasang dari file APK. Buka Info aplikasi
                        Expense Tracker, ketuk menu titik tiga di kanan atas, pilih <strong>Izinkan setelan
                            terbatas</strong>, lalu coba lagi.</p>
                </details>
            </div>

            <div x-show="connected && app?.permission && stopped">
                <p class="font-semibold text-red-700">Pembaca notifikasi berhenti</p>
                <p class="mt-1">Izinnya menyala, tapi HP ini menghentikan layanannya. Transaksi baru tidak tercatat sampai
                    layanannya hidup lagi.</p>
                <ol class="mt-2 list-decimal list-inside space-y-1">
                    <li>Nyalakan <strong>Mulai otomatis</strong> (Autostart) untuk Expense Tracker.</li>
                    <li>Ubah penghemat baterainya menjadi <strong>Tidak ada pembatasan</strong>.</li>
                    <li>Kembali ke sini, lalu ketuk Sambungkan lagi.</li>
                </ol>
                <div class="mt-3 grid grid-cols-2 gap-2 font-semibold">
                    <button type="button" @click="window.ETApp.openAutostartSettings()"
                        class="rounded-xl bg-gray-100 py-3 text-gray-700 hover:bg-gray-200">Buka setelan</button>
                    <button type="button" @click="reconnect()"
                        class="rounded-xl bg-blue-600 py-3 text-white hover:bg-blue-700">Sambungkan lagi</button>
                </div>
                <p class="mt-3">Masih berhenti? Matikan lalu nyalakan lagi izinnya di
                    <button type="button" class="text-blue-700 underline" @click="window.ETApp.openNotificationSettings()">akses
                        notifikasi</button>, atau mulai ulang HP.</p>
            </div>

            <p x-show="connected && app?.permission && app?.running === false && !stopped">Menyambungkan pembaca notifikasi…</p>

            <div x-show="connected && app?.permission && app?.running !== false">
                <p class="font-semibold text-emerald-700">Aktif di HP ini</p>
                <p class="mt-1" x-show="app?.pending > 0"><span x-text="app?.pending"></span> notifikasi menunggu dikirim.</p>
                <p class="mt-1" x-show="!app?.pending">Transaksi baru muncul di sini beberapa saat setelah notifikasinya masuk.</p>
            </div>

            <p x-show="error" x-text="error" role="alert" class="mt-2 text-red-600"></p>
        </section>

        {{-- Perlu ditinjau --}}
        @if ($reviews->isNotEmpty())
            <section class="px-5 mt-6">
                <h2 class="text-gray-800 font-bold text-lg mb-3">Perlu ditinjau ({{ $reviews->count() }})</h2>
                @foreach ($reviews as $item)
                    <div class="bg-white rounded-xl p-4 mb-2 shadow-sm border-l-4 border-amber-400">
                        <div class="flex justify-between gap-3">
                            <span class="text-sm font-medium text-gray-800">{{ $item->app_name }}</span>
                            <span class="text-sm font-bold text-gray-800 shrink-0">{{ $rupiah($item->amount) }}</span>
                        </div>
                        <p class="mt-1 text-sm text-gray-600 break-words">{{ $item->title }} {{ $item->body }}</p>
                        <p class="mt-1 text-xs text-gray-500">{{ $item->posted_at->format('d/m/Y H:i') }} · {{ $item->reason }}</p>
                        <div class="mt-3 grid grid-cols-3 gap-2 text-sm font-semibold">
                            <form method="POST" action="{{ route('notifications.record', $item) }}">
                                @csrf
                                <input type="hidden" name="type" value="expense">
                                <button class="w-full rounded-lg bg-red-100 py-2.5 text-red-700 hover:bg-red-200">Keluar</button>
                            </form>
                            <form method="POST" action="{{ route('notifications.record', $item) }}">
                                @csrf
                                <input type="hidden" name="type" value="income">
                                <button class="w-full rounded-lg bg-emerald-100 py-2.5 text-emerald-700 hover:bg-emerald-200">Masuk</button>
                            </form>
                            <form method="POST" action="{{ route('notifications.dismiss', $item) }}">
                                @csrf
                                <button class="w-full rounded-lg bg-gray-100 py-2.5 text-gray-600 hover:bg-gray-200">Abaikan</button>
                            </form>
                        </div>
                    </div>
                @endforeach
            </section>
        @endif

        {{-- Rekap bulanan --}}
        <section class="px-5 mt-6">
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-gray-800 font-bold text-lg">Tercatat otomatis</h2>
                <div class="flex items-center text-sm font-medium text-gray-600">
                    <a href="{{ route('notifications.index', ['month' => $previousMonth]) }}" class="px-3 py-2" aria-label="Bulan sebelumnya">‹</a>
                    <span>{{ \Carbon\Carbon::parse($month)->format('m/Y') }}</span>
                    <a href="{{ route('notifications.index', ['month' => $nextMonth]) }}" class="px-3 py-2" aria-label="Bulan berikutnya">›</a>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3 mb-4">
                <div class="bg-white rounded-xl p-3 shadow-sm">
                    <div class="text-xs text-gray-500">Uang masuk</div>
                    <div class="font-bold text-emerald-600">{{ $rupiah($totalIncome) }}</div>
                </div>
                <div class="bg-white rounded-xl p-3 shadow-sm">
                    <div class="text-xs text-gray-500">Uang keluar</div>
                    <div class="font-bold text-red-600">{{ $rupiah($totalExpense) }}</div>
                </div>
            </div>

            @forelse ($recorded as $item)
                @if ($item->transaction)
                    <a href="{{ route('transactions.edit', $item->transaction) }}"
                        class="flex items-center gap-3 bg-white rounded-xl p-3 mb-2 shadow-sm hover:shadow-md transition-shadow">
                        <span class="w-10 h-10 rounded-full flex items-center justify-center text-lg shrink-0"
                            style="background-color: {{ $item->transaction->category->color ?? '#6b7280' }}">
                            @include('components.category-icon', ['icon' => $item->transaction->category->icon ?? 'circle'])
                        </span>
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm font-medium text-gray-800 truncate">{{ $item->transaction->note }}</span>
                            <span class="block text-xs text-gray-500 truncate">{{ $item->posted_at->format('d/m H:i') }} ·
                                {{ $item->app_name }} · {{ $item->transaction->category->name ?? 'Uncategorized' }}</span>
                        </span>
                        <span class="shrink-0 text-sm font-bold {{ $item->transaction->type === 'income' ? 'text-emerald-600' : 'text-red-600' }}">
                            {{ $item->transaction->type === 'income' ? '+' : '-' }}{{ number_format((float) $item->transaction->amount, 0, ',', '.') }}
                        </span>
                    </a>
                @else
                    <div class="bg-white rounded-xl p-3 mb-2 text-sm text-gray-400">
                        {{ $item->posted_at->format('d/m H:i') }} · {{ $item->note }} · transaksi sudah dihapus
                    </div>
                @endif
            @empty
                <p class="py-8 text-center text-sm text-gray-500">Belum ada transaksi dari notifikasi di bulan ini.</p>
            @endforelse
        </section>

        {{-- Perangkat --}}
        @if ($devices->isNotEmpty())
            <section class="px-5 mt-6 pb-8">
                <h2 class="text-gray-800 font-bold text-lg mb-3">Perangkat terhubung</h2>
                @foreach ($devices as $device)
                    <form method="POST" action="{{ route('notifications.devices.destroy', $device) }}"
                        data-install="{{ $device->install_id }}"
                        @submit="if (app?.installId === $el.dataset.install) window.ETApp.disconnectNotifications()"
                        class="flex items-center gap-3 bg-white rounded-xl p-3 mb-2 shadow-sm">
                        @csrf
                        @method('DELETE')
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm font-medium text-gray-800 truncate">{{ $device->name }}</span>
                            <span class="block text-xs text-gray-500">
                                {{ $device->last_used_at ? 'Terakhir mengirim ' . $device->last_used_at->diffForHumans() : 'Belum pernah mengirim' }}</span>
                        </span>
                        <button class="rounded-lg px-3 py-2 text-sm font-semibold text-red-600 hover:bg-red-50">Putuskan</button>
                    </form>
                @endforeach
            </section>
        @endif
    </div>

    <script>
        function notificationRecap() {
            return {
                app: null, // status dari aplikasi Android; null di browser
                busy: false,
                error: '',
                stopped: false,
                waited: 0,
                timer: null,
                userId: @json(auth()->id()),
                installs: @json($devices->pluck('install_id')),

                // Terhubung ke akun INI, dan belum diputus dari perangkat lain.
                get connected() {
                    return Boolean(this.app?.connected && this.app.userId === this.userId && this.installs.includes(this.app.installId));
                },

                refresh() {
                    if (document.hidden || !window.ETApp?.notificationStatus) return;
                    this.app = JSON.parse(window.ETApp.notificationStatus());

                    // Aplikasi menyambung ulang sendiri saat dibuka; tunggu dulu sebelum memperingatkan.
                    // (Versi 1.3.0 tidak mengirim "running".)
                    clearTimeout(this.timer);
                    if (this.connected && this.app.permission && this.app.running === false) {
                        this.waited++;
                        this.stopped = this.waited > 7;
                        this.timer = setTimeout(() => this.refresh(), 2000);
                    } else {
                        this.waited = 0;
                        this.stopped = false;
                    }
                },

                reconnect() {
                    this.waited = 0;
                    this.stopped = false;
                    window.ETApp.reconnectNotifications();
                    this.refresh();
                },

                async connect() {
                    this.busy = true;
                    this.error = '';
                    try {
                        const { data } = await window.axios.post(@json(route('notifications.devices.store', [], false)), {
                            install_id: this.app.installId,
                            name: this.app.deviceName,
                        });
                        window.ETApp.connectNotifications(data.token, this.userId);
                        this.installs.push(this.app.installId);
                        this.refresh();
                        if (!this.app.permission) window.ETApp.openNotificationSettings();
                    } catch (error) {
                        console.error(error);
                        this.error = 'Gagal menghubungkan HP ini. Coba lagi.';
                    } finally {
                        this.busy = false;
                    }
                },
            };
        }
    </script>
@endsection
