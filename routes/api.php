<?php

use App\Http\Controllers\Api\NotificationController;
use App\Http\Middleware\AuthenticateDevice;
use Illuminate\Support\Facades\Route;

// Dipanggil aplikasi Android di latar belakang (tanpa sesi login), memakai token perangkat.
Route::post('/notifications', [NotificationController::class, 'store'])
    ->middleware(['throttle:60,1', AuthenticateDevice::class]);
