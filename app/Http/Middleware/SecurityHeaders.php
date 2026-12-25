<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan untuk semua halaman aplikasi.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        // Jangan boleh ditampilkan di dalam iframe situs lain (clickjacking).
        $headers->set('X-Frame-Options', 'SAMEORIGIN');
        // Browser tidak menebak-nebak jenis file (mis. menjalankan teks sebagai skrip).
        $headers->set('X-Content-Type-Options', 'nosniff');
        // URL lengkap (berisi ?month= dsb.) tidak dikirim ke situs lain.
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        // Fitur perangkat yang tidak dipakai aplikasi ini dimatikan.
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        // HSTS: browser selalu memakai HTTPS untuk domain ini. Hanya dikirim lewat HTTPS.
        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
