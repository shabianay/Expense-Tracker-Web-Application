<?php

namespace App\Http\Middleware;

use App\Models\NotificationDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Token perangkat ("Authorization: Bearer ...") untuk mengirim notifikasi. Tidak memberi akses lain. */
class AuthenticateDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $device = $token === '' ? null : NotificationDevice::where('token_hash', hash('sha256', $token))->first();

        if ($device === null) {
            return response()->json(['message' => 'Perangkat tidak terhubung.'], 401);
        }

        $device->update(['last_used_at' => now()]);
        $request->attributes->set('device', $device);

        return $next($request);
    }
}
