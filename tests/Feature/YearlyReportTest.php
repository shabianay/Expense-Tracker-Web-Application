<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class YearlyReportTest extends TestCase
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

        $tx = fn ($cat, $type, $amount, $date, $userId = null, $note = null) => Transaction::create([
            'user_id' => $userId ?? $this->user->id, 'category_id' => $cat->id, 'type' => $type,
            'amount' => $amount, 'transaction_date' => $date, 'note' => $note,
        ]);

        // Tahun 2025 (yang diuji)
        $tx($salary, 'income', 5000000, '2025-01-01 00:00:00', null, 'awal tahun');
        $tx($food, 'expense', 100000, '2025-01-15 12:00:00');
        $tx($salary, 'income', 5000000, '2025-06-01 08:00:00');
        $tx($rent, 'expense', 1500000, '2025-06-03 08:00:00');
        $tx($food, 'expense', 250000.50, '2025-06-20 19:00:00');
        $tx($food, 'expense', 149999.50, '2025-12-31 23:59:59', null, 'akhir tahun');
        // Di luar 2025: tidak ikut
        $tx($food, 'expense', 777777, '2024-12-31 23:59:59');
        $tx($salary, 'income', 888888, '2026-01-01 00:00:00');
        // Milik pengguna lain: tidak boleh ikut
        $tx($otherCat, 'expense', 999999, '2025-06-10 08:00:00', $other->id);
    }

    public function test_yearly_totals_per_month_and_per_category(): void
    {
        $response = $this->actingAs($this->user)->get('/charts/yearly?year=2025')->assertOk();

        $this->assertSame(2025, $response->viewData('year'));
        $this->assertEquals(10000000, $response->viewData('totalIncome'));
        $this->assertEquals(2000000, $response->viewData('totalExpense'));
        $this->assertEquals(8000000, $response->viewData('balance'));
        $this->assertEquals(2000000 / 12, $response->viewData('averageExpense'));

        $months = collect($response->viewData('months'))->keyBy('key');
        $this->assertCount(12, $months);
        $this->assertEquals(['income' => 5000000, 'expense' => 100000, 'balance' => 4900000], Arr::only($months['2025-01'], ['income', 'expense', 'balance']));
        $this->assertEquals(1750000.5, $months['2025-06']['expense']);
        $this->assertEquals(149999.5, $months['2025-12']['expense']);
        $this->assertFalse($months['2025-03']['has_data']);
        $this->assertTrue($months['2025-12']['has_data']);

        $breakdown = $response->viewData('categoryBreakdown');
        $this->assertSame(['Rent', 'Food'], array_column($breakdown, 'name'));
        $this->assertEquals([1500000, 500000], array_column($breakdown, 'amount'));
        $this->assertEquals([75, 25], array_column($breakdown, 'percentage'));
        $this->assertSame('#4D96FF', $breakdown[0]['color']); // kategori tanpa warna
    }

    public function test_yearly_income_breakdown(): void
    {
        $breakdown = $this->actingAs($this->user)->get('/charts/yearly?year=2025&type=income')
            ->assertOk()->viewData('categoryBreakdown');

        $this->assertSame(['Salary'], array_column($breakdown, 'name'));
        $this->assertEquals([100], array_column($breakdown, 'percentage'));
    }

    public function test_page_shows_the_numbers(): void
    {
        $this->actingAs($this->user)->get('/charts/yearly?year=2025')
            ->assertOk()
            ->assertSeeInOrder(['Income 2025', 'Rp 10.000.000', 'Expense 2025', 'Rp 2.000.000', 'Rp 8.000.000'])
            ->assertSeeInOrder(['January', '5.000.000', '100.000', '4.900.000'])
            ->assertSee('Export 2025 (CSV)')
            ->assertSee(route('export', ['year' => 2025]))
            ->assertSee(route('charts.index', ['month' => '2025-06', 'type' => 'expense']))
            ->assertDontSee('999.999');
    }

    public function test_empty_year_and_average_for_current_year(): void
    {
        Carbon::setTestNow('2025-04-15 10:00:00');

        $response = $this->actingAs($this->user)->get('/charts/yearly')->assertOk();
        $this->assertSame(2025, $response->viewData('year'));
        $this->assertSame(4, $response->viewData('monthsElapsed'));
        $this->assertEquals(2000000 / 4, $response->viewData('averageExpense'));

        $this->actingAs($this->user)->get('/charts/yearly?year=2023')
            ->assertOk()
            ->assertSee('No expense in 2023');

        Carbon::setTestNow();
    }

    public function test_invalid_year_falls_back_to_current_year(): void
    {
        foreach (['abc', '1999', '99999', '2025.5'] as $bad) {
            $this->actingAs($this->user)->get('/charts/yearly?year='.$bad)
                ->assertOk()
                ->assertViewHas('year', now()->year);
        }
    }

    public function test_yearly_page_uses_few_queries(): void
    {
        $this->actingAs($this->user)->get('/charts/yearly?year=2025'); // pemanasan (session, user)

        DB::enableQueryLog();
        $this->actingAs($this->user)->get('/charts/yearly?year=2025')->assertOk();
        $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'transactions'));
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, $queries->count());
    }

    public function test_monthly_and_yearly_pages_link_to_each_other(): void
    {
        $this->actingAs($this->user)->get('/charts?month=2025-06&type=income')
            ->assertOk()
            ->assertSee(route('charts.yearly', ['year' => '2025', 'type' => 'income']));

        $this->actingAs($this->user)->get('/charts/yearly?year=2025&type=income')
            ->assertSee(route('charts.index', ['month' => '2025-12', 'type' => 'income']));
    }

    public function test_guests_are_redirected(): void
    {
        $this->get('/charts/yearly')->assertRedirect('/login');
    }

    public function test_export_whole_year(): void
    {
        $response = $this->actingAs($this->user)->get('/export?year=2025');

        $response->assertOk()->assertDownload('transactions_2025.csv');
        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));

        $this->assertSame('Date,Type,Category,Note,Amount', $lines[0]);
        $this->assertCount(1 + 6, $lines); // header + 6 transaksi 2025 milik pengguna ini
        $this->assertStringStartsWith('"2025-12-31 23:59:59",Expense,Food,"akhir tahun"', $lines[1]);
        $this->assertStringStartsWith('"2025-01-01 00:00:00",Income,Salary,"awal tahun"', end($lines));
        $this->assertStringNotContainsString('999999', $response->streamedContent());
        $this->assertStringNotContainsString('2024-12-31', $response->streamedContent());
        $this->assertStringNotContainsString('2026-01-01', $response->streamedContent());
    }

    public function test_export_rejects_invalid_year(): void
    {
        $this->actingAs($this->user)->get('/export?year=abc')->assertNotFound();
    }
}
