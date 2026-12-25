@extends('layouts.app')

@push('head-scripts')
    @vite('resources/js/charts.js')
@endpush

@php
    $rupiah = fn ($value) => 'Rp '.number_format($value, 0, ',', '.');
    $yearUrl = fn ($y, $t = null) => route('charts.yearly', ['year' => $y, 'type' => $t ?? $type]);
    $hasData = $totalIncome > 0 || $totalExpense > 0;
@endphp

@section('content')
    <div>
        {{-- Header --}}
        <div class="bg-white border-b border-gray-100 px-5 py-3 flex items-center justify-between">
            <h1 class="text-lg font-semibold text-gray-800">Charts</h1>
            <div class="flex items-center gap-2">
                <a href="{{ $yearUrl($year - 1) }}" class="text-gray-400 hover:text-gray-600 p-1 rounded hover:bg-gray-100" aria-label="Previous year">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                    </svg>
                </a>
                <select onchange="window.location.href = this.value" aria-label="Year"
                    class="text-sm border border-gray-300 rounded-lg px-3 py-1 text-gray-700 focus:outline-none focus:ring-2 focus:ring-blue-500 w-28">
                    @foreach (array_reverse($years) as $y)
                        <option value="{{ $yearUrl($y) }}" @selected($y === $year)>{{ $y }}</option>
                    @endforeach
                </select>
                <a href="{{ $yearUrl($year + 1) }}" class="text-gray-400 hover:text-gray-600 p-1 rounded hover:bg-gray-100" aria-label="Next year">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                    </svg>
                </a>
            </div>
        </div>

        @include('app.charts.partials.period-toggle', [
            'active' => 'yearly',
            'monthlyUrl' => route('charts.index', [
                'month' => $year === now()->year ? now()->format('Y-m') : $year.'-12',
                'type' => $type,
            ]),
            'yearlyUrl' => $yearUrl($year),
        ])

        {{-- Ringkasan setahun --}}
        <div class="px-5 pt-5 grid grid-cols-2 gap-3">
            <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-100">
                <div class="text-gray-500 text-xs mb-1">Income {{ $year }}</div>
                <div class="text-emerald-500 font-bold text-lg">{{ $rupiah($totalIncome) }}</div>
            </div>
            <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-100">
                <div class="text-gray-500 text-xs mb-1">Expense {{ $year }}</div>
                <div class="text-red-500 font-bold text-lg">{{ $rupiah($totalExpense) }}</div>
            </div>
            <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-100">
                <div class="text-gray-500 text-xs mb-1">Balance</div>
                <div class="font-bold text-lg {{ $balance < 0 ? 'text-red-500' : 'text-blue-600' }}">
                    {{ $balance < 0 ? '-' : '' }}{{ $rupiah(abs($balance)) }}
                </div>
            </div>
            <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-100">
                <div class="text-gray-500 text-xs mb-1">Avg. expense / month</div>
                <div class="text-gray-800 font-bold text-lg">{{ $monthsElapsed > 0 ? $rupiah($averageExpense) : '-' }}</div>
            </div>
        </div>

        {{-- Grafik per bulan --}}
        <div class="px-5 pt-5">
            <div class="bg-white rounded-2xl p-5 shadow-sm border border-gray-100">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-sm font-semibold text-gray-700">Income vs Expense</h2>
                    <div class="flex items-center gap-3 text-xs text-gray-500">
                        <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-emerald-500"></span>Income</span>
                        <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-red-500"></span>Expense</span>
                    </div>
                </div>
                <div class="relative h-56">
                    <canvas id="yearlyChart" aria-label="Income and expense per month in {{ $year }}" role="img"></canvas>
                </div>
            </div>
        </div>

        {{-- Tabel per bulan --}}
        <div class="px-5 pt-5">
            <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
                <table class="w-full text-xs">
                    <thead class="bg-gray-50 text-gray-500">
                        <tr>
                            <th class="text-left font-semibold px-4 py-2.5">Month</th>
                            <th class="text-right font-semibold px-2 py-2.5">Income</th>
                            <th class="text-right font-semibold px-2 py-2.5">Expense</th>
                            <th class="text-right font-semibold px-4 py-2.5">Balance</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($months as $m)
                            <tr class="{{ $m['has_data'] ? 'hover:bg-blue-50/50 cursor-pointer' : 'text-gray-300' }}"
                                @if ($m['has_data']) onclick="window.location.href='{{ route('charts.index', ['month' => $m['key'], 'type' => $type]) }}'" @endif>
                                <td class="px-4 py-2.5 font-medium {{ $m['has_data'] ? 'text-gray-700' : '' }}">
                                    @if ($m['has_data'])
                                        <a href="{{ route('charts.index', ['month' => $m['key'], 'type' => $type]) }}" class="hover:underline">{{ $m['name'] }}</a>
                                    @else
                                        {{ $m['name'] }}
                                    @endif
                                </td>
                                @if ($m['has_data'])
                                    <td class="px-2 py-2.5 text-right text-emerald-600">{{ number_format($m['income'], 0, ',', '.') }}</td>
                                    <td class="px-2 py-2.5 text-right text-red-500">{{ number_format($m['expense'], 0, ',', '.') }}</td>
                                    <td class="px-4 py-2.5 text-right font-semibold {{ $m['balance'] < 0 ? 'text-red-500' : 'text-gray-700' }}">{{ number_format($m['balance'], 0, ',', '.') }}</td>
                                @else
                                    <td class="px-2 py-2.5 text-right">-</td>
                                    <td class="px-2 py-2.5 text-right">-</td>
                                    <td class="px-4 py-2.5 text-right">-</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-gray-50 font-bold">
                        <tr>
                            <td class="px-4 py-3 text-gray-700">Total</td>
                            <td class="px-2 py-3 text-right text-emerald-600">{{ number_format($totalIncome, 0, ',', '.') }}</td>
                            <td class="px-2 py-3 text-right text-red-500">{{ number_format($totalExpense, 0, ',', '.') }}</td>
                            <td class="px-4 py-3 text-right {{ $balance < 0 ? 'text-red-500' : 'text-blue-600' }}">{{ number_format($balance, 0, ',', '.') }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        {{-- Per kategori --}}
        <div class="px-5 pt-5">
            <div class="flex bg-gray-100 rounded-xl p-1 gap-4">
                <a href="{{ $yearUrl($year, 'expense') }}"
                    class="flex-1 text-center py-2 rounded-lg text-sm font-semibold transition-all border {{ $type === 'expense' ? 'bg-red-500 text-white shadow border-transparent' : 'text-gray-500 border-gray-300 bg-white' }}">
                    Expense
                </a>
                <a href="{{ $yearUrl($year, 'income') }}"
                    class="flex-1 text-center py-2 rounded-lg text-sm font-semibold transition-all border {{ $type === 'income' ? 'bg-emerald-500 text-white shadow border-transparent' : 'text-gray-500 border-gray-300 bg-white' }}">
                    Income
                </a>
            </div>
        </div>

        <div class="px-5 pt-5">
            <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100">
                @if (count($categoryBreakdown) > 0)
                    <div class="max-w-[260px] mx-auto mb-6">
                        <canvas id="categoryChart" aria-label="{{ ucfirst($type) }} per category in {{ $year }}" role="img"></canvas>
                    </div>
                    <div class="space-y-3">
                        @include('app.charts.partials.category-list')
                    </div>
                @else
                    <p class="text-center text-sm text-gray-400 py-6">No {{ $type }} in {{ $year }}</p>
                @endif
            </div>
        </div>

        {{-- Export setahun --}}
        <div class="px-5 pt-5 pb-8">
            <a href="{{ route('export', ['year' => $year]) }}"
                class="flex items-center justify-center gap-2 w-full bg-white hover:bg-gray-50 text-gray-700 font-semibold text-sm py-3 rounded-xl border border-gray-200 shadow-sm transition-colors">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                </svg>
                Export {{ $year }} (CSV)
            </a>
        </div>
    </div>
    <script>
        // Modul (charts.js) dijalankan setelah HTML selesai di-parse, sebelum DOMContentLoaded.
        document.addEventListener('DOMContentLoaded', function () {
            const rupiah = (v) => 'Rp ' + new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(v);
            const compact = (v) => new Intl.NumberFormat('id-ID', { notation: 'compact', maximumFractionDigits: 1 }).format(v);
            const months = @json($months);

            new Chart(document.getElementById('yearlyChart'), {
                type: 'bar',
                data: {
                    labels: months.map((m) => m.short),
                    datasets: [
                        { label: 'Income', data: months.map((m) => m.income), backgroundColor: '#10b981', borderRadius: 4 },
                        { label: 'Expense', data: months.map((m) => m.expense), backgroundColor: '#ef4444', borderRadius: 4 },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: { callbacks: { label: (c) => c.dataset.label + ': ' + rupiah(c.parsed.y) } },
                    },
                    scales: {
                        x: { grid: { display: false }, ticks: { font: { size: 10 } } },
                        y: { beginAtZero: true, ticks: { font: { size: 10 }, callback: (v) => compact(v) } },
                    },
                },
            });

            const categoryCanvas = document.getElementById('categoryChart');
            if (categoryCanvas) {
                const categories = @json($categoryBreakdown);
                new Chart(categoryCanvas, {
                    type: 'doughnut',
                    data: {
                        labels: categories.map((c) => c.name),
                        datasets: [{ data: categories.map((c) => c.amount), backgroundColor: categories.map((c) => c.color) }],
                    },
                    options: {
                        cutout: '70%',
                        plugins: {
                            legend: { display: false },
                            tooltip: { callbacks: { label: (c) => c.label + ': ' + rupiah(c.parsed) } },
                        },
                    },
                });
            }
        });
    </script>
@endsection
