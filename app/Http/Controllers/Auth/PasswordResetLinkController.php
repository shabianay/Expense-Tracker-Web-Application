<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class PasswordResetLinkController extends Controller
{
    public const LINK_SENT = 'Jika email tersebut terdaftar, link untuk membuat password baru sudah kami kirim. '
        .'Cek kotak masuk atau folder spam.';

    public const SEND_FAILED = 'Email belum bisa dikirim saat ini. Coba lagi beberapa saat lagi.';

    public function create(): View
    {
        return view('auth.forgot-password');
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        try {
            Password::sendResetLink(['email' => Str::lower(trim($request->string('email')))]);
        } catch (Throwable $e) {
            report($e);

            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => self::SEND_FAILED]);
        }

        // Pesan yang sama untuk email terdaftar, tidak terdaftar, atau yang baru saja meminta link,
        // supaya halaman ini tidak bisa dipakai untuk mengecek email siapa saja yang terdaftar.
        return back()->with('status', self::LINK_SENT);
    }
}
