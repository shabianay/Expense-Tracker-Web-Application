<?php

namespace App\Services;

class MoneyText
{
    /**
     * Angka dari teks, format Indonesia maupun Inggris:
     * "1.250.000", "1.250.000,00", "50,000.00", "25000" . Pemisah terakhir yang diikuti
     * tepat 1-2 digit adalah desimal; sisanya pemisah ribuan.
     */
    public static function toNumber(string $text): float
    {
        $decimal = '';
        if (preg_match('/^(.*\d)[.,](\d{1,2})$/', $text, $m)) {
            [$text, $decimal] = [$m[1], $m[2]];
        }

        return (float) (preg_replace('/\D/', '', $text).'.'.($decimal === '' ? '0' : $decimal));
    }
}
