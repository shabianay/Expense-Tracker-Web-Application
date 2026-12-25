<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use RuntimeException;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Budi',
            'email' => 'budi@example.com',
            'password' => Hash::make('password-lama'),
        ]);
    }

    /** Minta link reset dan kembalikan token yang dikirim lewat email. */
    private function requestToken(User $user): string
    {
        $token = null;
        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($n) use (&$token) {
            $token = $n->token;

            return true;
        });

        return $token;
    }

    public function test_login_page_links_to_forgot_password(): void
    {
        $this->get('/login')->assertOk()->assertSee(route('password.request'), false)->assertSee('Lupa password?');
    }

    public function test_forgot_password_page_can_be_rendered(): void
    {
        $this->get('/forgot-password')->assertOk()->assertSee('Kirim Link Reset');
    }

    public function test_reset_link_is_emailed_to_registered_user(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        $this->from('/forgot-password')
            ->post('/forgot-password', ['email' => 'Budi@Example.com '])
            ->assertRedirect('/forgot-password')
            ->assertSessionHas('status', PasswordResetLinkController::LINK_SENT);

        Notification::assertSentTo($user, ResetPasswordNotification::class);
    }

    public function test_unknown_email_gets_the_same_answer_and_no_email(): void
    {
        Notification::fake();
        $this->makeUser();

        $this->from('/forgot-password')
            ->post('/forgot-password', ['email' => 'tidak-ada@example.com'])
            ->assertRedirect('/forgot-password')
            ->assertSessionHas('status', PasswordResetLinkController::LINK_SENT)
            ->assertSessionHasNoErrors();

        Notification::assertNothingSent();
    }

    public function test_mail_failure_shows_a_friendly_error(): void
    {
        Password::shouldReceive('sendResetLink')->once()->andThrow(new RuntimeException('SMTP mati'));

        $this->from('/forgot-password')
            ->post('/forgot-password', ['email' => 'budi@example.com'])
            ->assertRedirect('/forgot-password')
            ->assertSessionHasErrors(['email' => PasswordResetLinkController::SEND_FAILED]);
    }

    public function test_reset_email_is_in_indonesian_and_links_to_the_reset_page(): void
    {
        $user = $this->makeUser();

        // Kirim sungguhan lewat mailer "array" (phpunit.xml), supaya locale notifikasi ikut diuji.
        $user->notify(new ResetPasswordNotification('token-uji'));

        $messages = app('mail.manager')->mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $html = $email->getHtmlBody();
        $resetUrl = url(route('password.reset', ['token' => 'token-uji', 'email' => 'budi@example.com'], false));

        $this->assertSame('Atur ulang password Expense Tracker', $email->getSubject());
        $this->assertSame('budi@example.com', $email->getTo()[0]->getAddress());
        $this->assertStringContainsString(e($resetUrl), $html);
        $this->assertStringContainsString('Buat Password Baru', $html);
        $this->assertStringContainsString('berlaku selama 60 menit', $html);
        $this->assertStringContainsString('tidak bisa diklik', $html);
        $this->assertStringContainsString('Hak cipta dilindungi.', $html);
        $this->assertStringNotContainsString("If you're having trouble", $html);
        $this->assertStringNotContainsString('Regards', $html);
        $this->assertSame('en', app()->getLocale(), 'locale aplikasi tidak boleh ikut berubah');
    }

    public function test_reset_password_page_can_be_rendered(): void
    {
        $this->get('/reset-password/abc?email=budi@example.com')
            ->assertOk()
            ->assertSee('Simpan Password Baru')
            ->assertSee('value="budi@example.com"', false)
            ->assertSee('name="referrer" content="no-referrer"', false);
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Notification::fake();
        $user = $this->makeUser();
        $oldRememberToken = 'lama-'.str_repeat('x', 55);
        $user->forceFill(['remember_token' => $oldRememberToken])->save();
        $token = $this->requestToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'budi@example.com',
            'password' => 'password-baru-123',
            'password_confirmation' => 'password-baru-123',
        ])->assertRedirect(route('login'))->assertSessionHas('status', NewPasswordController::RESET_DONE);

        $user->refresh();
        $this->assertTrue(Hash::check('password-baru-123', $user->password));
        $this->assertNotSame($oldRememberToken, $user->remember_token);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'budi@example.com']);

        // Login dengan password lama gagal, dengan password baru berhasil.
        $this->post('/login', ['email' => 'budi@example.com', 'password' => 'password-lama']);
        $this->assertGuest();
        $this->post('/login', ['email' => 'budi@example.com', 'password' => 'password-baru-123']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_link_works_only_once(): void
    {
        Notification::fake();
        $user = $this->makeUser();
        $token = $this->requestToken($user);
        $data = [
            'token' => $token,
            'email' => 'budi@example.com',
            'password' => 'password-baru-123',
            'password_confirmation' => 'password-baru-123',
        ];

        $this->post('/reset-password', $data)->assertRedirect(route('login'));

        $this->from('/reset-password/'.$token)
            ->post('/reset-password', ['password' => 'lagi-lagi-123', 'password_confirmation' => 'lagi-lagi-123'] + $data)
            ->assertSessionHasErrors(['email' => NewPasswordController::INVALID_LINK]);
        $this->assertTrue(Hash::check('password-baru-123', $user->fresh()->password));
    }

    public function test_invalid_token_is_rejected(): void
    {
        $user = $this->makeUser();

        $this->from('/reset-password/salah')
            ->post('/reset-password', [
                'token' => 'salah',
                'email' => 'budi@example.com',
                'password' => 'password-baru-123',
                'password_confirmation' => 'password-baru-123',
            ])
            ->assertRedirect('/reset-password/salah')
            ->assertSessionHasErrors(['email' => NewPasswordController::INVALID_LINK]);

        $this->assertTrue(Hash::check('password-lama', $user->fresh()->password));
    }

    public function test_expired_token_is_rejected(): void
    {
        Notification::fake();
        $user = $this->makeUser();
        $token = $this->requestToken($user);

        $this->travel(61)->minutes();

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'budi@example.com',
            'password' => 'password-baru-123',
            'password_confirmation' => 'password-baru-123',
        ])->assertSessionHasErrors(['email' => NewPasswordController::INVALID_LINK]);

        $this->assertTrue(Hash::check('password-lama', $user->fresh()->password));
    }

    public function test_reset_logs_the_account_out_of_other_sessions(): void
    {
        Notification::fake();
        config(['session.driver' => 'database']);
        $user = $this->makeUser();
        $other = User::create(['name' => 'Lain', 'email' => 'lain@example.com', 'password' => Hash::make('x')]);
        foreach ([[$user->id, 'sesi-a'], [$user->id, 'sesi-b'], [$other->id, 'sesi-lain']] as [$userId, $id]) {
            DB::table('sessions')->insert([
                'id' => $id, 'user_id' => $userId, 'ip_address' => '127.0.0.1',
                'user_agent' => 'test', 'payload' => '', 'last_activity' => time(),
            ]);
        }
        $token = $this->requestToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'budi@example.com',
            'password' => 'password-baru-123',
            'password_confirmation' => 'password-baru-123',
        ])->assertRedirect(route('login'));

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_requests_are_rate_limited(): void
    {
        Notification::fake();

        for ($i = 0; $i < 6; $i++) {
            $this->post('/forgot-password', ['email' => "orang{$i}@example.com"])->assertRedirect();
        }

        $this->post('/forgot-password', ['email' => 'orang7@example.com'])->assertStatus(429);
    }

    public function test_logged_in_users_are_sent_to_the_dashboard(): void
    {
        $this->actingAs($this->makeUser())
            ->get('/forgot-password')
            ->assertRedirect(route('dashboard'));
    }
}
