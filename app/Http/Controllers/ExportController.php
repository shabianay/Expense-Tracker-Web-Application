<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ExportController extends Controller
{
    /** CSV transaksi satu bulan (?month=YYYY-MM) atau satu tahun penuh (?year=YYYY). */
    public function export(Request $request)
    {
        $userId = $this->getUserId();

        if ($request->filled('year')) {
            $year = filter_var($request->input('year'), FILTER_VALIDATE_INT);
            abort_unless($year !== false && $year >= 2000 && $year <= 2100, 404);
            $start = Carbon::create($year, 1, 1)->startOfDay();
            $end = Carbon::create($year, 12, 31)->endOfDay();
            $filename = "transactions_{$year}.csv";
        } else {
            $month = $request->input('month', Carbon::now()->format('Y-m'));
            $start = Carbon::parse($month)->startOfMonth();
            $end = Carbon::parse($month)->endOfMonth();
            $filename = "transactions_{$month}.csv";
        }

        $transactions = Transaction::with('category')->where('user_id', $userId)->whereBetween('transaction_date', [$start, $end])->orderByDesc('transaction_date')->get();

        return response()->streamDownload(function () use ($transactions) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['Date', 'Type', 'Category', 'Note', 'Amount']);
            foreach ($transactions as $transaction) {
                fputcsv($file, [$transaction->transaction_date->format('Y-m-d H:i:s'), ucfirst($transaction->type), $transaction->category?->name ?? 'Unknown', $transaction->note ?? '', $transaction->amount]);
            }
            fclose($file);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
