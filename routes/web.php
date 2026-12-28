<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ChartController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\NotificationRecapController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\TransactionController;
use Illuminate\Support\Facades\Route;

// Auth Routes (Guest)
Route::middleware('guest')->group(function () {
    Route::get('register', [RegisteredUserController::class, 'create'])->name('register');
    // Batasi pendaftaran massal dan tebak-tebakan password dari satu IP.
    Route::post('register', [RegisteredUserController::class, 'store'])->middleware('throttle:6,1');
    Route::get('login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:20,1');
});

// App Routes (Authenticated)
Route::middleware('auth')->group(function () {
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::get('/', function () {
        return redirect()->route('dashboard');
    });

    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Scan struk: teks hasil OCR di perangkat -> nominal, tanggal, toko, kategori.
    Route::post('/receipts/parse', [ReceiptController::class, 'parse'])->middleware('throttle:30,1')->name('receipts.parse');

    // Rekap Notifikasi Uang
    Route::get('/notifications', [NotificationRecapController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/devices', [NotificationRecapController::class, 'connect'])->middleware('throttle:10,1')->name('notifications.devices.store');
    Route::delete('/notifications/devices/{device}', [NotificationRecapController::class, 'disconnect'])->name('notifications.devices.destroy');
    Route::post('/notifications/{notification}/record', [NotificationRecapController::class, 'record'])->name('notifications.record');
    Route::post('/notifications/{notification}/dismiss', [NotificationRecapController::class, 'dismiss'])->name('notifications.dismiss');

    Route::resource('transactions', TransactionController::class);
    Route::resource('categories', CategoryController::class);
    Route::post('/categories/reorder', [CategoryController::class, 'reorder'])->middleware('throttle:30,1')->name('categories.reorder');
    Route::get('/charts', [ChartController::class, 'index'])->name('charts.index');
    Route::get('/charts/yearly', [ChartController::class, 'yearly'])->name('charts.yearly');
    Route::get('/export', [ExportController::class, 'export'])->name('export');
});
