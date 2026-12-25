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
            $year = $this->validYear($request->query('year'));
            abort_if($year === null, 404);
            $start = Carbon::create($year, 1, 1)->startOfDay();
            $end = Carbon::create($year, 12, 31)->endOfDay();
            $filename = "transactions_{$year}.csv";
        } else {
            // Bulan tidak valid: 404, jangan diam-diam mengunduh bulan lain.
            $month = $request->filled('month') ? $this->validMonth($request->query('month')) : Carbon::now()->format('Y-m');
            abort_if($month === null, 404);
            $start = Carbon::parse($month)->startOfMonth();
            $end = Carbon::parse($month)->endOfMonth();
            $filename = "transactions_{$month}.csv";
        }

        $transactions = Transaction::with('category')->where('user_id', $userId)->whereBetween('transaction_date', [$start, $end])->orderByDesc('transaction_date')->get();

        return response()->streamDownload(function () use ($transactions) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['Date', 'Type', 'Category', 'Note', 'Amount']);
            foreach ($transactions as $transaction) {
                fputcsv($file, [
                    $transaction->transaction_date->format('Y-m-d H:i:s'),
                    ucfirst($transaction->type),
                    self::safeCell($transaction->category?->name ?? 'Unknown'),
                    self::safeCell($transaction->note ?? ''),
                    $transaction->amount,
                ]);
            }
            fclose($file);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Cegah "CSV/formula injection": teks yang diawali = + - @ (atau tab/CR) dijalankan
     * sebagai rumus oleh Excel/Sheets. Awali dengan ' supaya tampil sebagai teks biasa.
     */
    private static function safeCell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
