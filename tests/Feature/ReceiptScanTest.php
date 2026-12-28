<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceiptScanTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_text_fills_the_form_with_own_category(): void
    {
        foreach (['b@example.com', 'a@example.com'] as $email) {
            $user = User::create(['name' => 'A', 'email' => $email, 'password' => 'password']);
            CategorySeeder::seedForUser($user);
        }
        $shopping = Category::where('user_id', $user->id)->where('name', 'Shopping')->sole();

        $this->actingAs($user)->postJson('/receipts/parse', ['text' => "ALFAMART\nROTI TAWAR 18.300\nTOTAL 18.300\nTUNAI 20.000"])
            ->assertOk()
            ->assertJson(['amount' => 18300, 'merchant' => 'ALFAMART', 'category_id' => $shopping->id, 'date' => null]);

        $this->postJson('/receipts/parse', ['texts' => ["ALFAMART\nTOTAL 18.300", 'TOTAL 18.300']])
            ->assertOk()
            ->assertJson(['amount' => 18300, 'amount_sure' => true, 'merchant' => 'ALFAMART', 'category_id' => $shopping->id]);

        $this->get('/transactions/create')->assertOk()->assertSee('Scan struk');
    }

    public function test_login_and_text_are_required(): void
    {
        $this->postJson('/receipts/parse', ['text' => 'x'])->assertUnauthorized();

        $user = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password']);
        $this->actingAs($user)->postJson('/receipts/parse', [])->assertUnprocessable();
        $this->postJson('/receipts/parse', ['texts' => []])->assertUnprocessable();
    }
}
