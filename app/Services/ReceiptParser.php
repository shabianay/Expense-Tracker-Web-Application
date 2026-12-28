<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/** Mengambil total, tanggal, dan nama toko dari teks hasil OCR struk belanja. */
class ReceiptParser
{
    // Angka beribuan ("12.500", "12,500.00", "12 500") atau angka polos minimal 3 digit.
    private const NUMBER = '/(?<![\d.,])(?:\d{1,3}(?:[.,] ?\d{3})+(?:[.,]\d{2})?|\d{1,3}(?: \d{3})+|\d{3,9}(?:[.,]\d{2})?)(?![\d])/';

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6, 'jul' => 7,
        'agu' => 8, 'ags' => 8, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'des' => 12, 'dec' => 12];

    /** Toko yang sering muncul; satu huruf salah baca ("Alfanart") dibetulkan. */
    private const SHOPS = ['alfamart', 'alfamidi', 'indomaret', 'superindo', 'hypermart', 'transmart', 'carrefour',
        'pertamina', 'starbucks', 'mcdonalds', 'guardian', 'watsons', 'gramedia', 'miniso', 'uniqlo'];

    /**
     * Mencocokkan beberapa pembacaan foto yang sama. Nominal dianggap pasti kalau dua pembacaan
     * sepakat, atau kalau struknya sendiri membuktikannya (lihat isProven).
     *
     * @param  string[]  $texts
     * @return array{amount: ?float, date: ?string, time: ?string, merchant: ?string, amount_sure: bool}
     */
    public function parseReadings(array $texts): array
    {
        $readings = array_map(fn ($text) => $this->parse($text), array_values($texts));
        $votes = [];
        foreach ($readings as $i => $reading) {
            if ($reading['amount'] !== null) {
                $key = (string) $reading['amount'];
                $votes[$key] = ($votes[$key] ?? 0) + ($this->isProven($texts[$i], $reading['amount']) ? 2 : 1);
            }
        }
        arsort($votes); // urutan tetap untuk nilai seri: pembacaan pertama menang

        $result = ['amount' => $votes ? (float) array_key_first($votes) : null];
        // Pembacaan yang nominalnya terpilih lebih dipercaya untuk isian lainnya.
        usort($readings, fn ($a, $b) => ($b['amount'] === $result['amount']) <=> ($a['amount'] === $result['amount']));
        foreach (['date', 'time', 'merchant'] as $field) {
            $result[$field] = collect($readings)->pluck($field)->first(fn ($value) => $value !== null);
        }

        $top = array_values($votes);
        // Foto yang jauh bisa salah baca dengan cara yang sama berkali-kali (0 jadi 8).
        $doubtful = collect($texts)->contains(fn ($text) => $this->isContradicted($text, $result['amount']));

        return $result + ['amount_sure' => $top && $top[0] >= 2 && $top[0] > ($top[1] ?? 0) && ! $doubtful];
    }

    /** Total sama dengan tunai dikurangi kembalian: tiga angka yang salah baca tidak akan cocok. */
    private function isProven(string $text, float $amount): bool
    {
        $lines = preg_split('/\R/u', $text);
        [$cash, $change] = $this->cashAndChange($lines);
        // Totalnya harus tertulis; kalau hanya hasil hitungan, tidak ada yang dibuktikan.
        $written = array_filter($lines, fn ($line) => $this->lastNumber($line) === $amount);

        return $written && $cash !== null && $change !== null && $cash - $change === $amount;
    }

    /** @return array{amount: ?float, date: ?string, time: ?string, merchant: ?string} */
    public function parse(string $text): array
    {
        // Tepi kertas terbaca sebagai 1-2 karakter lepas, dipisah spasi lebar dari isi baris.
        $text = preg_replace('/^[ \t]*\S{1,2}[ \t]{2,}(?=\S)|[ \t]{3,}\S[ \t]*$/mu', '', $text);
        $lines = array_values(array_filter(
            array_map(fn ($l) => trim(preg_replace('/\s+/u', ' ', $l)), preg_split('/\R/u', $text)),
            fn ($l) => $l !== ''
        ));

        return [
            'amount' => $this->total($lines),
            'date' => $this->date($lines),
            'time' => $this->time($lines),
            'merchant' => $this->merchant($lines),
        ];
    }

    private function total(array $lines): ?float
    {
        // OCR sering membaca "TOTAL" sebagai "T0TAL" / "TOTA1" / "TORAL".
        $total = 't[o0][tr]a[l1i|]';
        $skip = "/\\b(sub ?-?$total|subt[o0]t|$total (item|qty|disc|diskon|hemat|barang|pcs|produk|poin|point|pajak|ppn|jual))/iu";
        $patterns = [
            "/\\b(grand ?$total|$total (bayar|pembayaran|belanja|tagihan|akhir|harga|due|amount|transaksi)|jumlah bayar|harus dibayar|amount due)/iu",
            "/\\b$total\\b/iu",
            '/\b(jumlah|netto|tagihan)\b/iu',
        ];

        // Struk yang memakai pemisah ribuan memakainya di semua harga; angka polos di sana salah baca.
        $grouped = '/\d[.,] ?\d{3}(?!\d)/';
        $strict = count(preg_grep($grouped, $lines)) >= 2;
        $dateOrTime = '/\d[\/:]\s?\d/';
        $read = function (string $line) use ($strict, $grouped, $dateOrTime): ?float {
            if (($strict && ! preg_match($grouped, $line)) || preg_match($dateOrTime, $line)) {
                return null;
            }

            return $this->lastNumber($line);
        };

        foreach ($patterns as $pattern) {
            // Dari bawah: total akhir selalu setelah subtotal, diskon, dan pajak.
            for ($i = count($lines) - 1; $i >= 0; $i--) {
                if (! preg_match($pattern, $lines[$i]) || preg_match($skip, $lines[$i])) {
                    continue;
                }
                $value = $read($lines[$i]);
                // Angkanya kadang terbaca di baris berikutnya; baris itu tidak boleh punya label sendiri.
                if ($value === null && isset($lines[$i + 1]) && ! preg_match('/\p{L}{3}/u', $lines[$i + 1])) {
                    $value = $read($lines[$i + 1]);
                }
                if ($value !== null) {
                    return $value;
                }
            }
        }

        // Baris total tidak terbaca: uang tunai dikurangi kembalian.
        [$cash, $change] = $this->cashAndChange($lines);

        return $cash !== null && $change !== null && $cash > $change ? $cash - $change : null;
    }

    /** Tunai dan kembaliannya terbaca, tapi selisihnya bukan total ini. */
    private function isContradicted(string $text, ?float $amount): bool
    {
        [$cash, $change] = $this->cashAndChange(preg_split('/\R/u', $text));

        return $change !== null && $cash > $amount && $cash - $change !== $amount;
    }

    /** @return array{?float, ?float} */
    private function cashAndChange(array $lines): array
    {
        return [
            $this->labelled($lines, '/\b(tunai|cash|bayar)\b/iu'),
            $this->labelled($lines, '/\b(kembali(an)?|change)\b/iu'),
        ];
    }

    private function labelled(array $lines, string $pattern): ?float
    {
        foreach ($lines as $line) {
            if (preg_match($pattern, $line) && ($value = $this->lastNumber($line)) !== null) {
                return $value;
            }
        }

        return null;
    }

    private function lastNumber(string $line): ?float
    {
        // Huruf O/o di antara angka hampir pasti nol.
        $line = preg_replace('/(?<=[\d.,])[oO](?=[\d.,oO]|$|\s)/', '0', $line);
        if (! preg_match_all(self::NUMBER, $line, $m)) {
            return null;
        }
        $value = MoneyText::toNumber(str_replace(' ', '', end($m[0])));

        return $value >= 100 && $value <= 9999999999999.99 ? $value : null;
    }

    private function date(array $lines): ?string
    {
        foreach ($lines as $line) {
            if (preg_match('/(?<!\d)(20\d{2})[-\/.](\d{1,2})[-\/.](\d{1,2})(?!\d)/', $line, $m)) {
                $parts = [$m[1], $m[2], $m[3]];
            } elseif (preg_match('/(?<!\d)(\d{1,2})[-\/.](\d{1,2})[-\/.](20\d{2}|\d{2})(?!\d)/', $line, $m)) {
                $parts = [$m[3], $m[2], $m[1]];
            } elseif (preg_match('/(?<!\d)(\d{1,2})[ \-\/.]?(jan|feb|mar|apr|mei|may|jun|jul|agu|ags|aug|sep|okt|oct|nov|des|dec)\p{L}*[ \-\/.,\']*(20\d{2}|\d{2})(?!\d)/iu', $line, $m)) {
                $parts = [$m[3], self::MONTHS[strtolower($m[2])], $m[1]];
            } else {
                continue;
            }

            [$year, $month, $day] = array_map('intval', $parts);
            $year += $year < 100 ? 2000 : 0;
            if (! checkdate($month, $day, $year)) {
                continue;
            }
            $date = Carbon::create($year, $month, $day);
            // Struk dari masa depan / lebih dari 5 tahun lalu berarti salah baca.
            if ($date->between(now()->subYears(5), now()->addDay())) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private function time(array $lines): ?string
    {
        foreach ($lines as $line) {
            // "Buka 07:00 - 22:00" adalah jam buka, bukan jam transaksi.
            if (preg_match('/\b(buka|open|jam operasional)\b/iu', $line)) {
                continue;
            }
            if (preg_match('/(?<![\d:.])([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?(?![\d:])/', $line, $m)) {
                return sprintf('%02d:%02d', $m[1], $m[2]);
            }
        }

        return null;
    }

    private function merchant(array $lines): ?string
    {
        foreach (array_slice($lines, 0, 6) as $line) {
            // Sudah masuk isi struk: nama tokonya memang tidak ada di foto.
            if (preg_match('/\b(t[o0]tal|tunai|kembali(an)?|lunas|subtotal)\b/iu', $line)) {
                return null;
            }
            $name = trim(preg_replace('/^[^\p{L}\d]+|[^\p{L}\d.)]+$/u', '', $line));
            $letters = preg_match_all('/\p{L}/u', $name);
            if ($letters < 4 || $letters < mb_strlen($name) * 0.6 || ! preg_match('/\p{L}{3}/u', $name)) {
                continue; // Logo yang terbaca sebagai simbol, nomor telepon, tanggal
            }
            if (preg_match('/^(j[l1i]|jln|jalan|telp|tel|npwp|struk|nota|receipt|invoice|selamat datang|welcome|tanggal|kasir|no)\b/iu', $name)) {
                continue;
            }

            return mb_substr($this->fixShopName($name), 0, 60);
        }

        return null;
    }

    private function fixShopName(string $name): string
    {
        return preg_replace_callback('/\b[A-Za-z0-9]{6,}\b/', function ($m) {
            foreach (self::SHOPS as $shop) {
                if (levenshtein(strtolower($m[0]), $shop) === 1) {
                    return ucfirst($shop);
                }
            }

            return $m[0];
        }, $name);
    }
}
