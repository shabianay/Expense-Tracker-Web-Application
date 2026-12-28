<?php

namespace Tests\Unit;

use App\Services\NotificationParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotificationParserTest extends TestCase
{
    public static function recorded(): array
    {
        return [
            ['BCA mobile', 'Transfer Berhasil', 'Transfer ke BUDI SANTOSO sebesar Rp 150.000,00 berhasil', 'expense', 150000, 'BUDI SANTOSO (BCA mobile)'],
            ['BCA mobile', 'm-Transfer', 'Transfer masuk Rp. 50,000.00 dari SITI AMINAH ke rekening 1234567890', 'income', 50000, 'SITI AMINAH (BCA mobile)'],
            ['GoPay', 'Pembayaran berhasil', 'Kamu bayar Rp25.000 ke Kopi Kenangan. Saldo GoPay Rp100.000', 'expense', 25000, 'Kopi Kenangan (GoPay)'],
            ['DANA', 'Uang masuk', 'Kamu menerima uang Rp75.500 dari ANDI', 'income', 75500, 'ANDI (DANA)'],
            ['OVO', 'OVO', 'Saldo kamu berkurang Rp12.000 untuk pembayaran di INDOMARET', 'expense', 12000, 'INDOMARET (OVO)'],
            ["Livin' by Mandiri", 'Transaksi Debit', 'Biaya admin Rp2.500. Transaksi debit Rp1.250.000 pada 28/12 berhasil', 'expense', 1250000, null],
            ['BRImo', 'Dana Masuk', 'Dana masuk IDR 5.000.000,00 dari PT MAJU JAYA', 'income', 5000000, 'PT MAJU JAYA (BRImo)'],
            ['GoPay', 'Refund', 'Pengembalian dana Rp30.000 dari pembayaran di Tokopedia telah masuk', 'income', 30000, null],
            ['Bank Jago', 'Transfer Rp200rb berhasil', '', 'expense', 200000, null],
            ['DANA', 'Merchant', 'Kamu menerima pembayaran Rp10.000 dari RINA', 'income', 10000, 'RINA (DANA)'],
            ['blu', 'Payment successful', 'You paid IDR 45,000 to Netflix', 'expense', 45000, 'Netflix (blu)'],
            ['BRImo', 'Pembayaran tagihan berhasil', 'Pembayaran tagihan listrik Rp300.000 berhasil', 'expense', 300000, null],
        ];
    }

    #[DataProvider('recorded')]
    public function test_clear_transactions_are_recorded(string $app, string $title, string $body, string $type, float $amount, ?string $note): void
    {
        $result = (new NotificationParser)->parse($app, $title, $body);

        $this->assertNotNull($result);
        $this->assertSame(['recorded', $type, $amount], [$result['status'], $result['type'], $result['amount']], json_encode($result));
        if ($note !== null) {
            $this->assertSame($note, $result['note']);
        }
    }

    public static function ignored(): array
    {
        return [
            'otp' => ['BCA', 'Kode OTP 123456 untuk transfer Rp500.000. Jangan berikan ke siapa pun'],
            'promo' => ['Promo', 'Bayar pakai GoPay, cashback hingga Rp50.000!'],
            'iklan dengan kata sudah' => ['Yuk!', 'Sudah coba bayar pakai QRIS? Dapatkan voucher Rp20.000'],
            'gagal' => ['Transfer gagal', 'Transfer ke BUDI Rp100.000 gagal diproses'],
            'menunggu' => ['Pembayaran', 'Menunggu pembayaran Rp100.000'],
            'tagihan' => ['Tagihan', 'Tagihan listrik Rp250.000 jatuh tempo besok, segera bayar'],
            'permintaan' => ['DANA', 'BUDI meminta uang Rp50.000'],
            'tanpa nominal' => ['Login', 'Anda login di perangkat baru'],
            'hanya saldo' => ['Info', 'Saldo rekening Anda Rp1.000.000'],
        ];
    }

    #[DataProvider('ignored')]
    public function test_everything_else_is_ignored(string $title, string $body): void
    {
        $this->assertNull((new NotificationParser)->parse('GoPay', $title, $body));
    }

    public function test_uncertain_ones_wait_for_review(): void
    {
        $parser = new NotificationParser;

        $this->assertSame('review', $parser->parse('GoPay', 'Top up berhasil', 'Top up GoPay Rp100.000 dari BCA berhasil')['status']);
        $this->assertSame('review', $parser->parse('BNI', 'Info', 'Transaksi Rp100.000 di rekening Anda')['status']);
        $this->assertSame('review', $parser->parse('DANA', 'Selamat', 'Pembayaran Rp10.000 berhasil, dapatkan voucher lagi')['status']);
    }

    public function test_long_numbers_are_masked_but_amounts_are_not(): void
    {
        $this->assertSame(
            'Rp1500000000 ke rek ••••7890, 28/12/2026',
            NotificationParser::mask('Rp1500000000 ke rek 1234567890, 28/12/2026')
        );
    }
}
