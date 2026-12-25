<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pengguna tidak boleh melihat, mengubah, atau menghapus data milik pengguna lain
 * (misalnya dengan mengganti ID di URL).
 */
class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $attacker;
    private Category $ownerCategory;
    private Category $attackerCategory;
    private Transaction $ownerTransaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => bcrypt('password')]);
        $this->attacker = User::create(['name' => 'Attacker', 'email' => 'attacker@example.com', 'password' => bcrypt('password')]);

        $this->ownerCategory = Category::create(['user_id' => $this->owner->id, 'name' => 'Gaji', 'type' => 'income', 'icon' => 'wallet', 'color' => '#00FF00', 'sort_order' => 1]);
        $this->attackerCategory = Category::create(['user_id' => $this->attacker->id, 'name' => 'Makan', 'type' => 'expense', 'icon' => 'utensils', 'color' => '#FF0000', 'sort_order' => 1]);

        $this->ownerTransaction = Transaction::create([
            'user_id' => $this->owner->id, 'category_id' => $this->ownerCategory->id, 'type' => 'income',
            'amount' => 5000000, 'note' => 'Gaji rahasia', 'transaction_date' => '2026-09-01 08:00:00',
        ]);
    }

    private function payload(int $categoryId): array
    {
        return ['amount' => 1, 'type' => 'expense', 'category_id' => $categoryId, 'note' => 'hacked', 'date' => '2026-09-02'];
    }

    // --- Transaksi milik orang lain --------------------------------------------

    public function test_cannot_view_other_users_transaction(): void
    {
        $this->actingAs($this->attacker)->get("/transactions/{$this->ownerTransaction->id}/edit")
            ->assertNotFound()
            ->assertDontSee('Gaji rahasia');
    }

    public function test_show_route_does_not_leak_other_users_transaction(): void
    {
        $this->actingAs($this->attacker)->followingRedirects()
            ->get("/transactions/{$this->ownerTransaction->id}")
            ->assertNotFound();
    }

    public function test_cannot_update_other_users_transaction(): void
    {
        $this->actingAs($this->attacker)
            ->put("/transactions/{$this->ownerTransaction->id}", $this->payload($this->attackerCategory->id))
            ->assertNotFound();

        $this->ownerTransaction->refresh();
        $this->assertEquals(5000000, $this->ownerTransaction->amount);
        $this->assertSame('Gaji rahasia', $this->ownerTransaction->note);
    }

    public function test_cannot_delete_other_users_transaction(): void
    {
        $this->actingAs($this->attacker)->delete("/transactions/{$this->ownerTransaction->id}")->assertNotFound();

        $this->assertDatabaseHas('transactions', ['id' => $this->ownerTransaction->id]);
    }

    // --- Kategori milik orang lain ---------------------------------------------

    public function test_cannot_view_other_users_category(): void
    {
        $this->actingAs($this->attacker)->get("/categories/{$this->ownerCategory->id}/edit")->assertNotFound();
    }

    public function test_cannot_update_other_users_category(): void
    {
        $this->actingAs($this->attacker)
            ->put("/categories/{$this->ownerCategory->id}", ['name' => 'hacked', 'type' => 'income'])
            ->assertNotFound();

        $this->assertSame('Gaji', $this->ownerCategory->fresh()->name);
    }

    public function test_cannot_delete_other_users_category(): void
    {
        $this->actingAs($this->attacker)->delete("/categories/{$this->ownerCategory->id}")->assertNotFound();

        $this->assertDatabaseHas('categories', ['id' => $this->ownerCategory->id]);
        $this->assertDatabaseHas('transactions', ['id' => $this->ownerTransaction->id, 'category_id' => $this->ownerCategory->id]);
    }

    public function test_cannot_reorder_other_users_categories(): void
    {
        $this->actingAs($this->attacker)
            ->postJson('/categories/reorder', ['ids' => [$this->ownerCategory->id]])
            ->assertUnprocessable(); // ID milik orang lain sekarang ditolak, bukan diam-diam diabaikan

        $this->assertEquals(1, $this->ownerCategory->fresh()->sort_order);
    }

    // --- Memakai kategori orang lain -------------------------------------------

    public function test_cannot_store_transaction_with_other_users_category(): void
    {
        $this->actingAs($this->attacker)
            ->post('/transactions', $this->payload($this->ownerCategory->id))
            ->assertSessionHasErrors('category_id');

        $this->assertDatabaseMissing('transactions', ['user_id' => $this->attacker->id]);
    }

    public function test_cannot_move_own_transaction_into_other_users_category(): void
    {
        $own = Transaction::create([
            'user_id' => $this->attacker->id, 'category_id' => $this->attackerCategory->id, 'type' => 'expense',
            'amount' => 1000, 'transaction_date' => '2026-09-03 08:00:00',
        ]);

        $this->actingAs($this->attacker)
            ->put("/transactions/{$own->id}", $this->payload($this->ownerCategory->id))
            ->assertSessionHasErrors('category_id');

        $this->assertSame($this->attackerCategory->id, $own->fresh()->category_id);
    }

    // --- Pemilik tetap bisa mengelola datanya ----------------------------------

    public function test_owner_can_still_manage_own_data(): void
    {
        $this->actingAs($this->owner);

        $this->get("/transactions/{$this->ownerTransaction->id}/edit")->assertOk()->assertSee('Gaji rahasia');
        $this->put("/transactions/{$this->ownerTransaction->id}", [
            'amount' => 6000000, 'type' => 'income', 'category_id' => $this->ownerCategory->id, 'note' => 'naik', 'date' => '2026-09-01',
        ])->assertRedirect('/dashboard')->assertSessionHasNoErrors();
        $this->assertEquals(6000000, $this->ownerTransaction->fresh()->amount);

        $this->get("/categories/{$this->ownerCategory->id}/edit")->assertOk();
        $this->delete("/transactions/{$this->ownerTransaction->id}")->assertRedirect('/dashboard');
        $this->assertDatabaseMissing('transactions', ['id' => $this->ownerTransaction->id]);
    }
}
