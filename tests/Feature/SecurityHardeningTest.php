<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Hasil audit keamanan & bug: input tidak valid, validasi data, CSV injection,
 * header keamanan, rate limit, dan hapus kategori "Uncategorized".
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $food;

    private Category $salary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => bcrypt('password')]);
        $this->food = Category::create(['user_id' => $this->user->id, 'name' => 'Food', 'type' => 'expense', 'icon' => 'utensils', 'color' => '#FF0000', 'sort_order' => 1]);
        $this->salary = Category::create(['user_id' => $this->user->id, 'name' => 'Salary', 'type' => 'income', 'icon' => 'wallet', 'color' => '#00FF00', 'sort_order' => 1]);
    }

    private function transaction(array $attributes = []): Transaction
    {
        return Transaction::create($attributes + [
            'user_id' => $this->user->id, 'category_id' => $this->food->id, 'type' => 'expense',
            'amount' => 25000, 'note' => null, 'transaction_date' => '2026-09-10 12:00:00',
        ]);
    }

    private function validTransaction(array $overrides = []): array
    {
        return $overrides + [
            'amount' => 25000, 'type' => 'expense', 'category_id' => $this->food->id,
            'note' => 'Makan', 'date' => '2026-09-10 12:00:00',
        ];
    }

    // --- Input URL tidak valid: dulu error 500 ----------------------------------

    public function test_invalid_month_falls_back_to_current_month(): void
    {
        foreach (['abc', '2026-13', '2026-1', '1999-01', '2026-09\'', 'x;y'] as $bad) {
            $this->actingAs($this->user)->get('/dashboard?month='.urlencode($bad))->assertOk()->assertViewHas('month', now()->format('Y-m'));
            $this->actingAs($this->user)->get('/charts?month='.urlencode($bad))->assertOk()->assertViewHas('month', now()->format('Y-m'));
        }

        $this->actingAs($this->user)->get('/dashboard?month[]=2026-09')->assertOk();
    }

    public function test_invalid_chart_type_falls_back_to_expense(): void
    {
        $this->actingAs($this->user)->get('/charts?type='.urlencode("income';alert(1)//"))
            ->assertOk()
            ->assertViewHas('type', 'expense')
            ->assertDontSee("alert(1)", false);
        $this->actingAs($this->user)->get('/transactions/create?type=hack')->assertOk()->assertViewHas('type', 'expense');
    }

    public function test_export_rejects_invalid_month_instead_of_crashing(): void
    {
        $this->actingAs($this->user)->get('/export?month=abc')->assertNotFound();
        $this->actingAs($this->user)->get('/export?month[]=2026-09')->assertNotFound();
        $this->actingAs($this->user)->get('/export')->assertOk();
    }

    // --- Validasi transaksi ---------------------------------------------------------

    public function test_transaction_category_must_match_its_type(): void
    {
        $this->actingAs($this->user)->from('/transactions/create')
            ->post('/transactions', $this->validTransaction(['type' => 'expense', 'category_id' => $this->salary->id]))
            ->assertRedirect('/transactions/create')
            ->assertSessionHasErrors('category_id');

        $t = $this->transaction();
        $this->actingAs($this->user)
            ->put("/transactions/{$t->id}", $this->validTransaction(['type' => 'income', 'category_id' => $this->food->id]))
            ->assertSessionHasErrors('category_id');

        $this->assertSame(1, Transaction::count());
    }

    public function test_transaction_amount_and_date_must_fit_the_database(): void
    {
        $this->actingAs($this->user)
            ->post('/transactions', $this->validTransaction(['amount' => '100000000000000']))
            ->assertSessionHasErrors('amount');
        $this->actingAs($this->user)
            ->post('/transactions', $this->validTransaction(['date' => '2040-01-01 00:00:00']))
            ->assertSessionHasErrors('date');
        $this->actingAs($this->user)
            ->post('/transactions', $this->validTransaction(['date' => '1960-01-01 00:00:00']))
            ->assertSessionHasErrors('date');

        $this->actingAs($this->user)->post('/transactions', $this->validTransaction(['amount' => '9999999999999.99']))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Transaction::count());
    }

    public function test_transaction_form_shows_errors_and_keeps_input(): void
    {
        $this->actingAs($this->user)->from('/transactions/create')
            ->post('/transactions', $this->validTransaction(['category_id' => $this->salary->id, 'note' => 'Kopi "susu"', 'amount' => '12500']));

        $this->actingAs($this->user)->get('/transactions/create')
            ->assertOk()
            ->assertSee('role="alert"', false)
            ->assertSee('category id is invalid')
            ->assertSee('note: "Kopi \\"susu\\""', false)
            ->assertSee('amountStr: "12500"', false)
            ->assertSee('date: "2026-09-10"', false);
    }

    public function test_new_transaction_form_uses_local_date_not_utc(): void
    {
        $html = $this->actingAs($this->user)->get('/transactions/create')->assertOk()->getContent();

        $this->assertStringNotContainsString('new Date().toISOString().split', $html);
        $this->assertStringContainsString('function localDate()', $html);
    }

    // --- Kategori -----------------------------------------------------------------

    public function test_category_color_must_be_a_hex_color(): void
    {
        foreach (['red;background:url(x)', 'javascript:x', '#12345', 'expression(1)'] as $bad) {
            $this->actingAs($this->user)
                ->post('/categories', ['name' => 'X', 'type' => 'expense', 'color' => $bad, 'icon' => 'circle'])
                ->assertSessionHasErrors('color');
        }
        $this->actingAs($this->user)
            ->post('/categories', ['name' => 'X', 'type' => 'expense', 'color' => str_repeat('🙂', 21)])
            ->assertSessionHasErrors('color');
        $this->actingAs($this->user)
            ->post('/categories', ['name' => 'X', 'type' => 'expense', 'color' => '#3b82f6', 'icon' => str_repeat('a', 21)])
            ->assertSessionHasErrors('icon');

        foreach (['#abc', '#3b82f6', '#3B82F6CC'] as $good) {
            $this->actingAs($this->user)
                ->post('/categories', ['name' => 'Ok '.$good, 'type' => 'expense', 'color' => $good, 'icon' => '🍕'])
                ->assertSessionHasNoErrors();
        }
    }

    public function test_used_category_cannot_change_type(): void
    {
        $this->transaction();

        $this->actingAs($this->user)->from("/categories/{$this->food->id}/edit")
            ->put("/categories/{$this->food->id}", ['name' => 'Food', 'type' => 'income', 'color' => '#FF0000', 'icon' => 'utensils'])
            ->assertSessionHasErrors('type');
        $this->assertSame('expense', $this->food->fresh()->type);

        // Kategori yang belum dipakai boleh pindah jenis.
        $empty = Category::create(['user_id' => $this->user->id, 'name' => 'Kosong', 'type' => 'expense', 'sort_order' => 2]);
        $this->actingAs($this->user)
            ->put("/categories/{$empty->id}", ['name' => 'Kosong', 'type' => 'income'])
            ->assertSessionHasNoErrors();
        $this->assertSame('income', $empty->fresh()->type);
    }

    public function test_deleting_uncategorized_keeps_its_transactions(): void
    {
        $uncategorized = Category::create(['user_id' => $this->user->id, 'name' => 'Uncategorized', 'type' => 'expense', 'sort_order' => 999]);
        $t = $this->transaction(['category_id' => $uncategorized->id, 'amount' => 70000]);

        $this->actingAs($this->user)->delete("/categories/{$uncategorized->id}")->assertRedirect(route('categories.index'));

        // Dulu: transaksi dipindah ke kategori itu sendiri, lalu ikut terhapus (cascade).
        $t = $t->fresh();
        $this->assertNotNull($t, 'transaksi tidak boleh ikut terhapus');
        $this->assertNotSame($uncategorized->id, $t->category_id);
        $this->assertSame('Uncategorized', $t->category->name);
        $this->assertDatabaseMissing('categories', ['id' => $uncategorized->id]);
    }

    public function test_deleting_a_category_moves_transactions_to_uncategorized(): void
    {
        $t = $this->transaction();

        $this->actingAs($this->user)->delete("/categories/{$this->food->id}");

        $this->assertSame('Uncategorized', $t->fresh()->category->name);
        $this->assertSame('expense', $t->fresh()->category->type);
    }

    public function test_reorder_only_accepts_own_categories_and_limits_size(): void
    {
        $other = User::create(['name' => 'B', 'email' => 'b@example.com', 'password' => bcrypt('password')]);
        $foreign = Category::create(['user_id' => $other->id, 'name' => 'Asing', 'type' => 'expense', 'sort_order' => 5]);

        $this->actingAs($this->user)->postJson('/categories/reorder', ['ids' => [$this->food->id, $foreign->id]])->assertUnprocessable();
        $this->assertSame(5, $foreign->fresh()->sort_order);

        $this->actingAs($this->user)->postJson('/categories/reorder', ['ids' => range(1, 501)])->assertUnprocessable();
        $this->actingAs($this->user)->postJson('/categories/reorder', ['ids' => [$this->food->id, $this->food->id]])->assertUnprocessable();

        $this->actingAs($this->user)->postJson('/categories/reorder', ['ids' => [$this->salary->id, $this->food->id]])->assertOk();
        $this->assertSame(2, $this->food->fresh()->sort_order);
    }

    // --- Export ---------------------------------------------------------------------

    public function test_export_neutralises_spreadsheet_formulas(): void
    {
        $this->transaction(['note' => '=HYPERLINK("http://evil.example","klik")']);
        $this->transaction(['note' => '+1+1', 'transaction_date' => '2026-09-11 12:00:00']);
        $this->transaction(['note' => '-2', 'transaction_date' => '2026-09-12 12:00:00']);
        $this->transaction(['note' => '@SUM(A1)', 'transaction_date' => '2026-09-13 12:00:00']);
        $this->transaction(['note' => 'biasa saja', 'transaction_date' => '2026-09-14 12:00:00']);
        $this->food->update(['name' => '=cmd|calc']);

        $csv = $this->actingAs($this->user)->get('/export?month=2026-09')->streamedContent();

        $this->assertStringContainsString('"\'=HYPERLINK(""http://evil.example"",""klik"")"', $csv);
        $this->assertStringContainsString("'+1+1", $csv);
        $this->assertStringContainsString("'-2", $csv);
        $this->assertStringContainsString("'@SUM(A1)", $csv);
        $this->assertStringContainsString("'=cmd|calc", $csv);
        $this->assertStringContainsString(',"biasa saja",', $csv);
        $this->assertStringContainsString(',25000.00', $csv); // nominal tidak diubah
    }

    // --- XSS ----------------------------------------------------------------------------

    public function test_category_names_cannot_break_out_of_chart_scripts(): void
    {
        $this->food->update(['name' => '</script><script>alert(1)</script>']);
        $this->transaction();

        foreach (['/charts?month=2026-09', '/charts/yearly?year=2026', '/dashboard?month=2026-09'] as $url) {
            $this->actingAs($this->user)->get($url)
                ->assertOk()
                ->assertDontSee('<script>alert(1)</script>', false);
        }
    }

    public function test_chart_js_is_no_longer_loaded_from_a_cdn(): void
    {
        $this->actingAs($this->user)->get('/charts')->assertOk()->assertDontSee('cdn.jsdelivr.net');
        $this->actingAs($this->user)->get('/charts/yearly')->assertOk()->assertDontSee('cdn.jsdelivr.net');
    }

    // --- Header & rate limit -----------------------------------------------------------

    public function test_security_headers_are_sent(): void
    {
        foreach (['/login', '/register'] as $url) {
            $this->get($url)
                ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
                ->assertHeader('Permissions-Policy')
                ->assertHeaderMissing('Strict-Transport-Security'); // bukan HTTPS
        }

        $this->actingAs($this->user)->get('https://localhost/dashboard')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_registration_is_rate_limited(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->post('/register', ['name' => 'X', 'email' => "x{$i}@example.com", 'password' => 'p', 'password_confirmation' => 'q']);
        }

        $this->post('/register', ['name' => 'X', 'email' => 'x9@example.com', 'password' => 'p', 'password_confirmation' => 'q'])->assertStatus(429);
    }

    public function test_login_is_rate_limited_per_ip_across_emails(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->post('/login', ['email' => "orang{$i}@example.com", 'password' => 'salah']);
        }

        $this->post('/login', ['email' => 'lain@example.com', 'password' => 'salah'])->assertStatus(429);
    }

    // --- Database -----------------------------------------------------------------------

    public function test_report_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('transactions', 'transactions_user_date_index'));
        $this->assertTrue(Schema::hasIndex('categories', 'categories_user_type_order_index'));
    }
}
