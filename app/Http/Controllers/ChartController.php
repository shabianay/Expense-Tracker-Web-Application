<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ChartController extends Controller
{
    public function index(Request $request)
    {
        $userId = $this->getUserId();
        $month = $request->input('month', Carbon::now()->format('Y-m'));
        $type = $request->input('type', 'expense');
        $startOfMonth = Carbon::parse($month)->startOfMonth();
        $endOfMonth = Carbon::parse($month)->endOfMonth();

        // Total per bulan untuk 6 bulan terakhir (termasuk bulan ini) dalam satu query.
        // Total bulan ini diambil dari hasil yang sama (sebelumnya 3 query SUM terpisah).
        $trendStartDate = Carbon::parse($month)->subMonths(5)->startOfMonth();
        $monthlyTotals = $this->monthlyTotals($userId, $trendStartDate, $endOfMonth);

        $current = $monthlyTotals[$startOfMonth->format('Y-m')] ?? null;
        $totalIncome = (float) ($current->income ?? 0);
        $totalExpense = (float) ($current->expense ?? 0);
        $balance = $totalIncome - $totalExpense;
        $dailySpent = $totalExpense / max(1, $startOfMonth->daysInMonth);

        $categoryTotal = match ($type) {
            'income' => $totalIncome,
            'expense' => $totalExpense,
            default => 0,
        };
        $categoryBreakdown = $this->categoryBreakdown($userId, $type, $startOfMonth, $endOfMonth, $categoryTotal);

        $trendData = [];
        for ($i = 5; $i >= 0; $i--) {
            $trendMonth = Carbon::parse($month)->subMonths($i);
            $monthKey = $trendMonth->format('Y-m');
            $income = (float) ($monthlyTotals[$monthKey]->income ?? 0);
            $expense = (float) ($monthlyTotals[$monthKey]->expense ?? 0);

            $trendData[] = ['month' => $trendMonth->format('M Y'), 'income' => $income, 'expense' => $expense, 'balance' => $income - $expense];
        }

        $summaryTable = $trendData;

        return view('app.charts.index', compact('month', 'totalIncome', 'totalExpense', 'balance', 'dailySpent', 'categoryBreakdown', 'trendData', 'summaryTable', 'type'));
    }

    /** Laporan satu tahun: total, per bulan (Jan-Des), dan per kategori. */
    public function yearly(Request $request)
    {
        $userId = $this->getUserId();
        $year = $this->requestedYear($request);
        $type = $request->input('type') === 'income' ? 'income' : 'expense';
        $start = Carbon::create($year, 1, 1)->startOfDay();
        $end = Carbon::create($year, 12, 31)->endOfDay();

        $monthlyTotals = $this->monthlyTotals($userId, $start, $end);

        $months = [];
        foreach (range(1, 12) as $m) {
            $date = Carbon::create($year, $m, 1);
            $key = $date->format('Y-m');
            $income = (float) ($monthlyTotals[$key]->income ?? 0);
            $expense = (float) ($monthlyTotals[$key]->expense ?? 0);

            $months[] = [
                'key' => $key,
                'short' => $date->format('M'),
                'name' => $date->format('F'),
                'income' => $income,
                'expense' => $expense,
                'balance' => $income - $expense,
                'has_data' => isset($monthlyTotals[$key]),
            ];
        }

        $totalIncome = array_sum(array_column($months, 'income'));
        $totalExpense = array_sum(array_column($months, 'expense'));
        $balance = $totalIncome - $totalExpense;

        // Rata-rata pengeluaran per bulan: tahun berjalan dibagi jumlah bulan yang sudah lewat.
        $now = Carbon::now();
        $monthsElapsed = $year < $now->year ? 12 : ($year === $now->year ? $now->month : 0);
        $averageExpense = $monthsElapsed > 0 ? $totalExpense / $monthsElapsed : 0;

        $categoryTotal = $type === 'income' ? $totalIncome : $totalExpense;
        $categoryBreakdown = $this->categoryBreakdown($userId, $type, $start, $end, $categoryTotal);

        $years = range(min($year, $now->year - 4), max($year, $now->year));

        return view('app.charts.yearly', compact(
            'year', 'type', 'months', 'totalIncome', 'totalExpense', 'balance',
            'averageExpense', 'monthsElapsed', 'categoryBreakdown', 'years'
        ));
    }

    /** Tahun dari ?year=, atau tahun ini kalau kosong/tidak masuk akal. */
    private function requestedYear(Request $request): int
    {
        $year = filter_var($request->input('year'), FILTER_VALIDATE_INT);

        return ($year !== false && $year >= 2000 && $year <= 2100) ? $year : Carbon::now()->year;
    }

    /** Total pemasukan & pengeluaran per bulan ("YYYY-MM") dalam satu query. */
    private function monthlyTotals(int $userId, Carbon $start, Carbon $end): Collection
    {
        return Transaction::where('user_id', $userId)
            ->whereBetween('transaction_date', [$start, $end])
            ->selectRaw($this->yearMonthExpression('transaction_date').' as month')
            ->selectRaw("SUM(CASE WHEN type = 'income' THEN amount ELSE 0 END) as income")
            ->selectRaw("SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END) as expense")
            ->groupBy('month')
            ->get()
            ->keyBy('month');
    }

    /** Total per kategori untuk satu jenis (income/expense) dalam rentang tanggal, terbesar dulu. */
    private function categoryBreakdown(int $userId, string $type, Carbon $start, Carbon $end, float $total): array
    {
        return Transaction::where('transactions.user_id', $userId)
            ->where('transactions.type', $type)
            ->whereBetween('transaction_date', [$start, $end])
            ->join('categories', 'transactions.category_id', '=', 'categories.id')
            ->select('categories.name', 'categories.color', 'categories.icon', DB::raw('SUM(transactions.amount) as amount'))
            ->groupBy('categories.id', 'categories.name', 'categories.color', 'categories.icon')
            ->orderByDesc('amount')
            ->get()
            ->map(fn ($row) => [
                'name' => $row->name,
                'color' => $row->color ?? '#4D96FF',
                'icon' => $row->icon ?? 'circle',
                'amount' => (float) $row->amount,
                'percentage' => $total > 0 ? round(($row->amount / $total) * 100, 1) : 0,
            ])
            ->all();
    }

    /** Ekspresi SQL "YYYY-MM" yang jalan di SQLite, MySQL/MariaDB, dan PostgreSQL. */
    private function yearMonthExpression(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => "DATE_FORMAT({$column}, '%Y-%m')",
            'pgsql' => "TO_CHAR({$column}, 'YYYY-MM')",
            default => "strftime('%Y-%m', {$column})",
        };
    }
}
