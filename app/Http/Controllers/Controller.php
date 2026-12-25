<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Carbon;

abstract class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    protected function getUserId(): int
    {
        return (int) auth()->id();
    }

    /**
     * Hentikan request kalau data bukan milik pengguna yang login.
     * Balas 404 (bukan 403) agar keberadaan data milik orang lain tidak ketahuan.
     */
    protected function ensureOwnedByUser(Model $model): void
    {
        abort_unless((int) $model->user_id === $this->getUserId(), 404);
    }

    /** "YYYY-MM" dari ?month= kalau valid (tahun 2000-2100), selain itu null. */
    protected function validMonth(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})$/', $value, $m)) {
            return null;
        }

        [$year, $month] = [(int) $m[1], (int) $m[2]];

        return ($year >= 2000 && $year <= 2100 && $month >= 1 && $month <= 12) ? $value : null;
    }

    /** Bulan dari ?month=, atau bulan ini kalau kosong/tidak valid (sebelumnya: error 500). */
    protected function requestedMonth(Request $request): string
    {
        return $this->validMonth($request->query('month')) ?? Carbon::now()->format('Y-m');
    }

    /** Tahun 2000-2100 dari nilai request, selain itu null. */
    protected function validYear(mixed $value): ?int
    {
        $year = filter_var($value, FILTER_VALIDATE_INT);

        return ($year !== false && $year >= 2000 && $year <= 2100) ? $year : null;
    }

    /** Jenis transaksi dari ?type=: hanya "income" atau "expense". */
    protected function requestedType(Request $request): string
    {
        return $request->query('type') === 'income' ? 'income' : 'expense';
    }
}
