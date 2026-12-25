<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Email "lupa password" dalam Bahasa Indonesia.
 *
 * Teks bawaan template email Laravel (salam, petunjuk link, footer) diterjemahkan di lang/id.json.
 */
class ResetPasswordNotification extends ResetPassword
{
    public function __construct(string $token)
    {
        parent::__construct($token);

        $this->locale('id');
    }

    protected function buildMailMessage($url): MailMessage
    {
        $minutes = config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

        return (new MailMessage)
            ->subject('Atur ulang password Expense Tracker')
            ->greeting('Halo!')
            ->line('Kami menerima permintaan untuk mengatur ulang password akun Expense Tracker Anda.')
            ->action('Buat Password Baru', $url)
            ->line("Link ini berlaku selama {$minutes} menit dan hanya bisa dipakai sekali.")
            ->line('Jika Anda tidak meminta ini, abaikan email ini. Password Anda tidak akan berubah.');
    }
}
