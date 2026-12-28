<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MoneyNotification;
use App\Models\NotificationDevice;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationRecapTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->makeUser('a@example.com');
    }

    private function makeUser(string $email): User
    {
        $user = User::create(['name' => 'A', 'email' => $email, 'password' => 'password']);
        CategorySeeder::seedForUser($user);

        return $user;
    }

    private function connect(?User $user = null, string $install = '11111111-1111-4111-8111-111111111111'): string
    {
        $token = $this->actingAs($user ?? $this->user)
            ->postJson('/notifications/devices', ['install_id' => $install, 'name' => 'HP'])
            ->assertCreated()->json('token');
        auth()->logout();

        return $token;
    }

    private function notification(string $text, array $extra = []): array
    {
        return $extra + ['id' => hash('sha256', $text), 'package' => 'com.gojek.gopay', 'title' => 'GoPay', 'text' => $text, 'posted_at' => '2026-12-28 09:30:00'];
    }

    private function send(string $token, array ...$notifications)
    {
        return $this->withToken($token)->postJson('/api/notifications', ['notifications' => $notifications]);
    }

    public function test_notification_becomes_a_transaction(): void
    {
        $token = $this->connect();

        $this->send($token, $this->notification('Pembayaran Rp25.000 ke Kopi Kenangan berhasil'))
            ->assertOk()->assertExactJson(['results' => ['recorded']]);

        $transaction = Transaction::sole();
        $this->assertSame($this->user->id, $transaction->user_id);
        $this->assertSame('expense', $transaction->type);
        $this->assertSame('25000.00', $transaction->amount);
        $this->assertSame('Kopi Kenangan (GoPay)', $transaction->note);
        $this->assertSame('Coffee', $transaction->category->name);
        $this->assertSame('2026-12-28 09:30:00', $transaction->transaction_date->format('Y-m-d H:i:s'));

        $this->actingAs($this->user)->get('/notifications?month=2026-12')->assertOk()->assertSee('Kopi Kenangan');
    }

    public function test_same_notification_is_recorded_once(): void
    {
        $token = $this->connect();
        $item = $this->notification('Pembayaran Rp25.000 ke Toko A berhasil');

        $this->send($token, $item, $item)->assertExactJson(['results' => ['recorded', 'duplicate']]);
        $this->send($token, $item)->assertExactJson(['results' => ['duplicate']]);
        // Aplikasi lain memberitakan pembayaran yang sama: jangan langsung dihitung dua kali.
        $this->send($token, $this->notification('Kamu bayar Rp25.000 di Toko A', ['package' => 'com.gojek.app']))
            ->assertExactJson(['results' => ['review']]);
        $this->assertSame(1, Transaction::count());
    }

    public function test_otp_and_promo_are_never_stored_and_account_numbers_are_masked(): void
    {
        $token = $this->connect();

        $this->send($token,
            $this->notification('Kode OTP 998877 untuk transfer Rp50.000'),
            $this->notification('Promo! Bayar hemat hingga Rp50.000'),
            $this->notification('Transfer ke rekening 1234567890 Rp75.000 berhasil'),
        )->assertExactJson(['results' => ['ignored', 'ignored', 'recorded']]);

        $this->assertStringNotContainsString('1234567890', json_encode([MoneyNotification::sole()->toArray(), Transaction::sole()->toArray()]));
    }

    public function test_token_is_required_hashed_and_revocable(): void
    {
        $item = $this->notification('Pembayaran Rp1.000 berhasil');
        $this->postJson('/api/notifications', ['notifications' => [$item]])->assertUnauthorized();
        $this->send('salah', $item)->assertUnauthorized();

        $old = $this->connect();
        $device = NotificationDevice::sole();
        $this->assertNotSame($old, $device->token_hash);

        $new = $this->connect(); // hubungkan ulang: token lama mati
        $this->assertSame(1, NotificationDevice::count());
        $this->send($old, $item)->assertUnauthorized();
        $this->send($new, $item)->assertOk();

        $this->actingAs($this->user)->delete("/notifications/devices/{$device->id}")->assertRedirect();
        $this->send($new, $item)->assertUnauthorized();
    }

    public function test_review_can_be_recorded_once_or_dismissed(): void
    {
        $token = $this->connect();
        $this->send($token,
            $this->notification('Top up Rp100.000 berhasil'),
            $this->notification('Top up Rp200.000 berhasil'),
        )->assertExactJson(['results' => ['review', 'review']]);
        [$first, $second] = MoneyNotification::orderBy('id')->get()->all();

        $this->actingAs($this->user);
        $this->get('/dashboard')->assertSee('Perlu ditinjau');
        $this->post("/notifications/{$first->id}/record", ['type' => 'income'])->assertRedirect();
        $this->post("/notifications/{$first->id}/record", ['type' => 'income'])->assertRedirect();
        $this->post("/notifications/{$second->id}/dismiss")->assertRedirect();

        $this->assertSame('100000.00', Transaction::sole()->amount);
        $this->assertSame('dismissed', $second->fresh()->status);

        // Transaksi yang dihapus tidak muncul lagi saat notifikasinya terkirim ulang.
        Transaction::sole()->delete();
        $this->get('/notifications?month=2026-12')->assertOk()->assertSee('transaksi sudah dihapus');
    }

    public function test_other_users_data_is_unreachable(): void
    {
        $this->send($this->connect(), $this->notification('Top up Rp100.000 berhasil'));
        $item = MoneyNotification::sole();
        $device = NotificationDevice::sole();

        $this->actingAs($this->makeUser('b@example.com'));
        $this->post("/notifications/{$item->id}/record", ['type' => 'income'])->assertNotFound();
        $this->post("/notifications/{$item->id}/dismiss")->assertNotFound();
        $this->delete("/notifications/devices/{$device->id}")->assertNotFound();
        $this->get('/notifications')->assertOk()->assertDontSee('100.000');
        $this->assertSame('review', $item->fresh()->status);
    }

    public function test_category_is_learned_from_previous_transactions(): void
    {
        $token = $this->connect();
        $pets = Category::where('user_id', $this->user->id)->where('name', 'Pets')->sole();
        Transaction::create(['user_id' => $this->user->id, 'category_id' => $pets->id, 'type' => 'expense', 'amount' => 1, 'note' => 'BUDI (GoPay)', 'transaction_date' => now()]);

        $this->send($token, $this->notification('Transfer ke BUDI Rp40.000 berhasil'))->assertOk();

        $this->assertSame($pets->id, Transaction::latest('id')->first()->category_id);
    }

    public function test_invalid_payload_is_rejected(): void
    {
        $token = $this->connect();
        $this->send($token, ['id' => 'x', 'package' => '<b>', 'posted_at' => 'kemarin'])->assertUnprocessable();
        $this->send($token)->assertUnprocessable();
    }

    /** APK dan server memakai daftar aplikasi yang sama. */
    public function test_android_app_list_matches_config(): void
    {
        $java = file_get_contents(base_path('android/app/src/main/java/id/my/expensetracker/MoneyApps.java'));
        preg_match_all('/^\s+"([a-zA-Z0-9_.]+)",?$/m', $java, $m);

        $this->assertEqualsCanonicalizing(array_keys(config('money_apps')), $m[1]);
    }
}
