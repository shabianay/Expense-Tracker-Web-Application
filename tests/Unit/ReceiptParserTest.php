<?php

namespace Tests\Unit;

use App\Services\ReceiptParser;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class ReceiptParserTest extends TestCase
{
    protected function setUp(): void
    {
        Carbon::setTestNow('2026-12-28 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function test_minimarket_receipt(): void
    {
        $text = "INDOMARET\nJL. MERDEKA NO 10 JAKARTA\nNPWP 01.337.994.6-092.000\n27.12.26-19:45/3.1.0/ANI\n"
            ."INDOMIE GRG 85G 3 3,100 9,300\nTEH BOTOL 2 4,500 9,000\nTOTAL ITEM 5\nHARGA JUAL : 18,300\n"
            ."TOTAL : 18,300\nTUNAI : 20,000\nKEMBALI : 1,700\nPPN 1,814";

        $this->assertSame(
            ['amount' => 18300.0, 'date' => '2026-12-27', 'time' => '19:45', 'merchant' => 'INDOMARET'],
            (new ReceiptParser)->parse($text)
        );
    }

    public function test_grand_total_wins_over_subtotal_tax_and_cash(): void
    {
        $text = "~~ == ~\nWarung Sate Pak Budi\nTelp 0812345678\n12 Des 2026 12:30\nSubtotal Rp 100.000\n"
            ."Total Diskon 5.000\nPajak 10% 9.500\nGrand Total Rp 104.500\nCash 150.000\nKembalian 45.500";
        $result = (new ReceiptParser)->parse($text);

        $this->assertSame(104500.0, $result['amount']);
        $this->assertSame('2026-12-12', $result['date']);
        $this->assertSame('Warung Sate Pak Budi', $result['merchant']);
    }

    public function test_amount_on_the_next_line_and_ocr_zero(): void
    {
        $this->assertSame(45000.0, (new ReceiptParser)->parse("Toko Maju\nT0TAL\nRp 45.0O0\nTerima kasih")['amount']);
    }

    public function test_cash_minus_change_when_total_is_unreadable(): void
    {
        $this->assertSame(35000.0, (new ReceiptParser)->parse("Toko\nT..A1 3S.0\nTUNAI 50.000\nKEMBALI 15.000")['amount']);
    }

    public function test_paper_edge_noise_is_dropped(): void
    {
        $result = (new ReceiptParser)->parse("Warung Sate Pak Budi          j\n:     Grand Total           Rp 84.700       1");

        $this->assertSame(['Warung Sate Pak Budi', 84700.0], [$result['merchant'], $result['amount']]);
    }

    public function test_misread_shop_name_is_fixed(): void
    {
        $result = (new ReceiptParser)->parse("Alfanart Jogja\nJ1. Kenangan\n18.7.2024 08:49\nTotal Rp38.000\nTunai Rp38.000\nLunas");

        $this->assertSame(
            ['amount' => 38000.0, 'date' => '2024-07-18', 'time' => '08:49', 'merchant' => 'Alfamart Jogja'],
            $result
        );
    }

    public function test_photo_of_only_the_bottom_has_no_shop_name(): void
    {
        $result = (new ReceiptParser)->parse("Total Rp38.000\nTunai Rp38.000\nLunas\nBarang yang sudah dibeli");

        $this->assertSame([38000.0, null], [$result['amount'], $result['merchant']]);
    }

    public function test_nothing_is_invented(): void
    {
        $this->assertSame(
            ['amount' => null, 'date' => null, 'time' => null, 'merchant' => null],
            (new ReceiptParser)->parse("## 12\n31/02/2026\n01/01/2031\nBuka 07:00 - 22:00")
        );
    }

    public function test_readings_vote_on_the_amount(): void
    {
        $parser = new ReceiptParser;

        $result = $parser->parseReadings(["TOTAL 33.880\n", "INDOMARET\nTOTAL 33.800", 'TOTAL 33.800']);
        $this->assertSame(33800.0, $result['amount']);
        $this->assertTrue($result['amount_sure']);
        $this->assertSame('INDOMARET', $result['merchant']);

        $this->assertFalse($parser->parseReadings(['TOTAL 33.880', 'TOTAL 33.800'])['amount_sure']);
        $this->assertNull($parser->parseReadings(['terima kasih'])['amount']);
    }

    public function test_cash_minus_change_proves_a_single_reading(): void
    {
        $parser = new ReceiptParser;

        $this->assertTrue($parser->parseReadings(["TOTAL 33.800\nTUNAI 50.000\nKEMBALI 16.200"])['amount_sure']);
        $this->assertFalse($parser->parseReadings(["TOTAL 33.880\nTUNAI 50.000\nKEMBALI 16.200"])['amount_sure']);
        // Dua pembacaan sepakat, tapi tunai dan kembaliannya membantah.
        $wrong = "TOTAL 33.880\nTUNAI 50.000\nKEMBALI 16.200";
        $this->assertFalse($parser->parseReadings([$wrong, $wrong])['amount_sure']);
        // Total tidak terbaca: nominal hasil hitungan tetap harus dicek pengguna.
        $this->assertFalse($parser->parseReadings(["TUNAI 50.000\nKEMBALI 16.200"])['amount_sure']);
    }

    public function test_dates_and_garbled_numbers_are_not_the_total(): void
    {
        $text = "1 CUIMIE ORIGINAL 19.000\nSubtotal 1 Produk 19.000\nTotal 19.000\nTransfer 19.000\nTotal Bayar";

        $this->assertSame(19000.0, (new ReceiptParser)->parse("$text .\n8/12/216 15:09")['amount']);
        $this->assertSame(19000.0, (new ReceiptParser)->parse("$text 35888 1 M")['amount']);
        $this->assertSame(25000.0, (new ReceiptParser)->parse("KOPI 25000\nTOTAL 25000")['amount']);
    }
}
