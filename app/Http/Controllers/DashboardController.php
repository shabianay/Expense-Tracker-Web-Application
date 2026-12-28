<?php

namespace App\Http\Controllers;

use App\Models\MoneyNotification;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $userId = $this->getUserId();
        $month = $this->requestedMonth($request);
        $startOfMonth = Carbon::parse($month)->startOfMonth();
        $endOfMonth = Carbon::parse($month)->endOfMonth();

        // Satu query untuk semua transaksi bulan ini; total dihitung dari hasil yang sama
        // (sebelumnya 2 query SUM tambahan ke database).
        $monthTransactions = Transaction::with('category')
            ->where('user_id', $userId)
            ->whereBetween('transaction_date', [$startOfMonth, $endOfMonth])
            ->orderByDesc('transaction_date')
            ->get();

        $totalIncome = $monthTransactions->where('type', 'income')->sum('amount');
        $totalExpense = $monthTransactions->where('type', 'expense')->sum('amount');
        $balance = $totalIncome - $totalExpense;

        $transactions = $monthTransactions
            ->groupBy(fn (Transaction $transaction) => $transaction->transaction_date->format('Y-m-d'))
            ->map(fn ($items, $date) => [
                'date' => $date,
                'dayExpense' => $items->where('type', 'expense')->sum('amount'),
                'dayIncome' => $items->where('type', 'income')->sum('amount'),
                'transactions' => $items,
            ])
            ->values();

        $reviewCount = MoneyNotification::where('user_id', $userId)->where('status', 'review')->count();

        return view('app.dashboard', compact('reviewCount', 'month', 'totalIncome', 'totalExpense', 'balance', 'transactions'));
    }
}
