<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Mengunci hasil perhitungan dashboard & grafik, supaya optimasi query
 * tidak mengubah angka yang tampil.
 */
class TotalsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => bcrypt('password')]);
        $other = User::create(['name' => 'B', 'email' => 'b@example.com', 'password' => bcrypt('password')]);

        $food = Category::create(['user_id' => $this->user->id, 'name' => 'Food', 'type' => 'expense', 'icon' => 'utensils', 'color' => '#FF0000', 'sort_order' => 1]);
        $rent = Category::create(['user_id' => $this->user->id, 'name' => 'Rent', 'type' => 'expense', 'icon' => 'home', 'color' => null, 'sort_order' => 2]);
        $salary = Category::create(['user_id' => $this->user->id, 'name' => 'Salary', 'type' => 'income', 'icon' => 'wallet', 'color' => '#00FF00', 'sort_order' => 1]);
        $otherCat = Category::create(['user_id' => $other->id, 'name' => 'Other', 'type' => 'expense', 'icon' => 'x', 'color' => '#000000', 'sort_order' => 1]);

        $tx = fn ($cat, $type, $amount, $date, $userId = null) => Transaction::create([
            'user_id' => $userId ?? $this->user->id, 'category_id' => $cat->id, 'type' => $type,
            'amount' => $amount, 'transaction_date' => $date,
        ]);

        // September 2026 (bulan yang diuji)
        $tx($salary, 'income', 1000000, '2026-09-01 08:00:00');
        $tx($food, 'expense', 25000.50, '2026-09-05 12:00:00');
        $tx($food, 'expense', 14999.50, '2026-09-05 19:00:00');
        $tx($rent, 'expense', 300000, '2026-09-30 23:59:00');
        // Bulan lain (masuk tren, tidak masuk total bulan ini)
        $tx($salary, 'income', 900000, '2026-07-10 08:00:00');
        $tx($food, 'expense', 50000, '2026-04-02 08:00:00');
        $tx($food, 'expense', 77000, '2026-03-31 08:00:00'); // di luar 6 bulan tren
        $tx($food, 'expense', 11111, '2026-10-01 00:00:00'); // bulan berikutnya
        // Milik pengguna lain: tidak boleh ikut terhitung
        $tx($otherCat, 'expense', 999999, '2026-09-10 08:00:00', $other->id);
    }

    public function test_dashboard_totals(): void
    {
        $response = $this->actingAs($this->user)->get('/dashboard?month=2026-09')->assertOk();

        $this->assertEquals(1000000, $response->viewData('totalIncome'));
        $this->assertEquals(340000, $response->viewData('totalExpense'));
        $this->assertEquals(660000, $response->viewData('balance'));

        $days = $response->viewData('transactions');
        $this->assertSame(['2026-09-30', '2026-09-05', '2026-09-01'], $days->pluck('date')->all());
        $sept5 = $days->firstWhere('date', '2026-09-05');
        $this->assertEquals(40000, $sept5['dayExpense']);
        $this->assertEquals(0, $sept5['dayIncome']);
        $this->assertCount(2, $sept5['transactions']);
    }

    public function test_chart_totals_breakdown_and_trend(): void
    {
        $response = $this->actingAs($this->user)->get('/charts?month=2026-09&type=expense')->assertOk();

        $this->assertEquals(1000000, $response->viewData('totalIncome'));
        $this->assertEquals(340000, $response->viewData('totalExpense'));
        $this->assertEquals(660000, $response->viewData('balance'));
        $this->assertEqualsWithDelta(340000 / 30, $response->viewData('dailySpent'), 0.001);

        $breakdown = $response->viewData('categoryBreakdown');
        $this->assertSame(['Rent', 'Food'], array_column($breakdown, 'name'));
        $this->assertEquals(300000, $breakdown[0]['amount']);
        $this->assertSame('#4D96FF', $breakdown[0]['color']);
        $this->assertEquals(88.2, $breakdown[0]['percentage']);
        $this->assertEquals(40000, $breakdown[1]['amount']);
        $this->assertEquals(11.8, $breakdown[1]['percentage']);

        $trend = $response->viewData('trendData');
        $this->assertSame(['Apr 2026', 'May 2026', 'Jun 2026', 'Jul 2026', 'Aug 2026', 'Sep 2026'], array_column($trend, 'month'));
        $this->assertEquals([0, 0, 0, 900000, 0, 1000000], array_column($trend, 'income'));
        $this->assertEquals([50000, 0, 0, 0, 0, 340000], array_column($trend, 'expense'));
    }

    public function test_chart_income_breakdown(): void
    {
        $response = $this->actingAs($this->user)->get('/charts?month=2026-09&type=income')->assertOk();

        $breakdown = $response->viewData('categoryBreakdown');
        $this->assertSame(['Salary'], array_column($breakdown, 'name'));
        $this->assertEquals(100, $breakdown[0]['percentage']);
    }

    public function test_pages_use_few_queries(): void
    {
        $this->actingAs($this->user);

        DB::enableQueryLog();
        $this->get('/dashboard?month=2026-09')->assertOk();
        $dashboard = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->get('/charts?month=2026-09')->assertOk();
        $charts = count(DB::getQueryLog());

        // Sebelum optimasi: dashboard 4 query, grafik 5 query.
        // Dashboard: transaksi, kategori, dan jumlah notifikasi yang perlu ditinjau.
        $this->assertLessThanOrEqual(3, $dashboard);
        $this->assertLessThanOrEqual(2, $charts);
    }
}
