<?php

namespace App\Services;

/**
 * Membaca teks notifikasi m-banking / e-wallet (Indonesia & Inggris).
 *
 * Aturan utama: hanya yang jelas yang dicatat otomatis. Yang ragu masuk "review",
 * dan promo, tagihan, OTP, atau transaksi gagal tidak disimpan sama sekali (null).
 */
class NotificationParser
{
    private const AMOUNT = '/(?:\bRp|\bIDR)\s*\.?\s*(\d(?:[\d.,]*\d)?)(?:\s*(rb|ribu|jt|juta)\b)?/iu';

    private const SECRET = '/\b(otp|kode (verifikasi|rahasia|akses|otorisasi)|verification code|passcode)\b/iu';

    private const FAILED = '/\b(gagal|dibatalkan|ditolak|tidak berhasil|belum berhasil|menunggu|pending|failed|declined|cancell?ed|unsuccessful|kedaluwarsa|expired)\b/iu';

    private const REFUND = '/\b(refund(ed)?|pengembalian (dana|uang)|(dana|uang|saldo)( \w+){0,2} dikembalikan)\b/iu';

    private const PROMO = '/\b(promo|diskon|discount|voucher|kupon|hingga|s\/d|s\.d|up to|klaim|claim|gratis|kesempatan|yuk|ayo|buruan|undian|hadiah|menangkan|dapatkan|pinjaman|paylater|ajukan|cuma|hanya|mulai dari|limit)\b/iu';

    private const BILL = '/\b(tagihan|jatuh tempo|segera bayar|permintaan|meminta|minta|request(ed|s)?|reminder|pengingat|due)\b/iu';

    private const SUCCESS = '/\b(berhasil|sukses|telah|sudah|successful(ly)?|success|selesai)\b/iu';

    private const TOP_UP = '/\b(top[\s-]?up|isi saldo|pindah saldo|pindah dana|antar rekening sendiri)\b/iu';

    private const INCOME = '/\b((uang|dana|transfer|saldo|pembayaran|transaksi|rekening)( \w+){0,2} masuk|(uang|dana|transfer) diterima|(me)?nerima (transfer|uang|dana|pembayaran|kiriman|saldo|rp|idr)|terima (transfer|uang|dana|rp|idr)|(menerima|dapat) (kiriman |transfer )?(uang|dana|transfer|saldo)|bertambah|dikreditkan|dikredit|transaksi kredit|mengirim(i|kan)?( \w+)? (kamu|anda)|(kepada|ke) (kamu|anda)|received|incoming|credited|sent you)\b/iu';

    private const EXPENSE = '/\b(pembayaran|membayar|bayar|dibayar|dibayarkan|pembelian|membeli|belanja|transfer ke|transfer keluar|(uang|dana|saldo|transaksi)( \w+){0,2} keluar|kirim uang|(mengirim|kirim|terkirim)|tarik tunai|penarikan|berkurang|didebit|didebet|didebitkan|transaksi debit|kartu debit|kartu kredit|dipotong|terpotong|payment|paid|purchase|spent|debited|withdrawal|transfer to|you sent)\b/iu';

    /**
     * @return array{status: string, type: ?string, amount: float, note: string, reason: ?string}|null
     */
    public function parse(string $appName, string $title, string $body): ?array
    {
        $title = self::clean($title);
        $body = self::clean($body);
        $text = trim($title.'. '.$body, '. ');

        if (preg_match(self::SECRET, $text) || preg_match(self::FAILED, $text)) {
            return null;
        }

        $amount = $this->amount($text);
        if ($amount === null) {
            return null;
        }

        $refund = (bool) preg_match(self::REFUND, $text);
        $success = (bool) preg_match(self::SUCCESS, $text);
        $income = $refund || preg_match(self::INCOME, $text);
        // "Pembayaran masuk" / "menerima pembayaran" adalah uang masuk, jangan terbaca sebagai membayar.
        $expenseText = preg_replace('/\b((me)?nerima pembayaran|pembayaran( \w+){0,2} masuk|incoming payment|payment received)\b/iu', ' ', $text);
        $expense = ! $refund && preg_match(self::EXPENSE, $expenseText);

        // Ajakan promo dan tagihan juga menyebut nominal dan kata "bayar", tapi uangnya belum bergerak.
        if (! $refund && ! $success && preg_match(self::BILL, $text)) {
            return null;
        }
        // "sudah/telah" juga dipakai iklan ("Sudah coba bayar pakai QRIS?"), jadi di sini harus "berhasil".
        $promo = ! $refund && preg_match(self::PROMO, $text);
        if ($promo && ! preg_match('/\b(berhasil|sukses|successful(ly)?)\b/iu', $text)) {
            return null;
        }

        $type = match (true) {
            $income && ! $expense => 'income',
            $expense && ! $income => 'expense',
            // Hanya "Transfer Rp... berhasil": di aplikasi sendiri, ini transfer keluar.
            ! $income && ! $expense && $success && preg_match('/\btransfer\b(?! dari\b)/iu', $text) === 1 => 'expense',
            default => null,
        };

        $result = [
            'status' => 'recorded',
            'type' => $type,
            'amount' => $amount,
            'note' => $this->note($appName, $title, $body, $type),
            'reason' => null,
        ];

        if (preg_match(self::TOP_UP, $text)) {
            return ['status' => 'review', 'reason' => 'Isi saldo / pindah saldo: bisa jadi hanya uang sendiri yang berpindah.'] + $result;
        }
        if ($promo) {
            return ['status' => 'review', 'reason' => 'Teksnya mirip promo.'] + $result;
        }
        if ($type === null) {
            return ['status' => 'review', 'reason' => 'Belum jelas uang masuk atau keluar.'] + $result;
        }

        return $result;
    }

    /** Samarkan nomor panjang (rekening, kartu, HP, referensi) sebelum disimpan; nominal dibiarkan. */
    public static function mask(string $text): string
    {
        return preg_replace_callback(
            '/((?:\bRp|\bIDR)\s*\.?\s*)?(?<!\d)\d(?:[ -]?\d){7,}(?!\d)/iu',
            fn ($m) => ($m[1] ?? '') !== '' ? $m[0] : '••••'.substr(preg_replace('/\D/', '', $m[0]), -4),
            $text
        );
    }

    private static function clean(string $text): string
    {
        return trim(preg_replace('/[\s\x{00A0}\x{200B}-\x{200F}]+/u', ' ', $text));
    }

    /** Nominal transaksi: nominal pertama yang bukan sisa saldo, biaya admin, atau cashback. */
    private function amount(string $text): ?float
    {
        if (! preg_match_all(self::AMOUNT, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $previousEnd = 0;
        foreach ($matches as $m) {
            $before = substr($text, $previousEnd, $m[0][1] - $previousEnd);
            $previousEnd = $m[0][1] + strlen($m[0][0]);
            // Hanya kalimat yang sama ("... berhasil. Saldo Anda Rp...").
            $before = preg_replace('/^.*[.;!\n]\s/su', '', $before);

            if (preg_match('/\b(biaya|admin|fee|cashback|poin|points?|bonus|hemat|limit|minimal|min)\b[^\d]*$/iu', $before)) {
                continue;
            }
            if (preg_match('/\b(saldo|sisa|balance)\b/iu', $before)
                && ! preg_match('/\b(bertambah|berkurang|masuk|keluar|dipotong|didebit|didebet|isi|top[\s-]?up|menerima|terima|ditambah|dikembalikan|increased|decreased)\b/iu', $before)) {
                continue;
            }

            $value = MoneyText::toNumber($m[1][0]);
            $value *= match (strtolower($m[2][0] ?? '')) {
                'rb', 'ribu' => 1_000,
                'jt', 'juta' => 1_000_000,
                default => 1,
            };

            // Batas kolom decimal(15,2).
            if ($value > 0 && $value <= 9999999999999.99) {
                return $value;
            }
        }

        return null;
    }

    /** "Nama pihak (Aplikasi)" kalau ketemu, selain itu judul notifikasinya. */
    private function note(string $appName, string $title, string $body, ?string $type): string
    {
        $words = $type === 'income' ? 'dari|from|oleh' : 'ke|kepada|di|to|at|merchant';
        $stop = 'sebesar|senilai|sejumlah|berhasil|sukses|telah|sudah|pada|tanggal|tgl|via|dengan|menggunakan|pakai|ref|no|ke|dari|melalui|untuk|was|is|on|has|using|with|successful|successfully|masuk|diterima|di';

        foreach ([$body, $title] as $text) {
            if (! preg_match_all("/\\b(?:$words)\\s+(.{2,80})/iu", $text, $found)) {
                continue;
            }
            foreach ($found[1] as $candidate) {
                $name = preg_split("/\\s(?:(?:$stop)\\b|(?:rp|idr)[\\s.]*\\d)|[.,;:!?()\\n]|\\s-\\s/iu", $candidate)[0];
                $name = trim(preg_replace('/\b[\dxX*•]{4,}\b|[*•]+\d*/u', '', $name));
                $isAccount = preg_match('/^(rek(ening)?|akun|saldo|kamu|anda|no(mor)?|kartu|bank|your|account|sini|aplikasi)\b/iu', $name);
                if (mb_strlen($name) >= 3 && ! $isAccount && preg_match('/\p{L}{2}/u', $name) && strcasecmp($name, $appName) !== 0) {
                    return mb_substr(self::mask($name), 0, 60)." ($appName)";
                }
            }
        }

        $title = trim(preg_replace(self::AMOUNT, '', $title));

        return $title === '' || strcasecmp($title, $appName) === 0
            ? $appName
            : mb_substr(self::mask($title), 0, 100)." ($appName)";
    }
}
