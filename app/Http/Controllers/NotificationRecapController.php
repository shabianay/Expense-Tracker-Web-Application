<?php

namespace App\Http\Controllers;

use App\Models\MoneyNotification;
use App\Models\NotificationDevice;
use App\Services\NotificationRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Halaman Rekap Notifikasi Uang dan pengaturan HP yang terhubung. */
class NotificationRecapController extends Controller
{
    public function index(Request $request)
    {
        $userId = $this->getUserId();
        $month = $this->requestedMonth($request);
        $start = Carbon::parse($month)->startOfMonth();

        // Yang perlu ditinjau selalu tampil, dari bulan mana pun.
        $reviews = MoneyNotification::where('user_id', $userId)->where('status', 'review')
            ->orderByDesc('posted_at')->limit(100)->get();

        $recorded = MoneyNotification::with('transaction.category')
            ->where('user_id', $userId)->where('status', 'recorded')
            ->whereBetween('posted_at', [$start, $start->copy()->endOfMonth()])
            ->orderByDesc('posted_at')->get();

        // Total memakai transaksinya: ikut berubah kalau diedit, dan yang dihapus tidak dihitung.
        $transactions = $recorded->pluck('transaction')->filter();

        return view('app.notifications.index', [
            'month' => $month,
            'previousMonth' => $start->copy()->subMonth()->format('Y-m'),
            'nextMonth' => $start->copy()->addMonth()->format('Y-m'),
            'reviews' => $reviews,
            'recorded' => $recorded,
            'totalIncome' => $transactions->where('type', 'income')->sum('amount'),
            'totalExpense' => $transactions->where('type', 'expense')->sum('amount'),
            'devices' => NotificationDevice::where('user_id', $userId)->orderByDesc('last_used_at')->get(),
        ]);
    }

    /** Hubungkan HP ini. Token hanya dikirim sekali; menghubungkan ulang mengganti token lama. */
    public function connect(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'install_id' => 'required|uuid',
            'name' => 'required|string|max:100',
        ]);

        $token = Str::random(64);
        $device = NotificationDevice::updateOrCreate(
            ['user_id' => $this->getUserId(), 'install_id' => $validated['install_id']],
            ['name' => $validated['name'], 'token_hash' => hash('sha256', $token)],
        );

        return response()->json(['device_id' => $device->id, 'token' => $token], 201);
    }

    public function disconnect(NotificationDevice $device): RedirectResponse
    {
        $this->ensureOwnedByUser($device);
        $device->delete();

        return redirect()->route('notifications.index')->with('success', 'Perangkat diputus.');
    }

    /** Catat notifikasi yang tadinya ragu, dengan jenis pilihan pengguna. */
    public function record(Request $request, MoneyNotification $notification, NotificationRecorder $recorder): RedirectResponse
    {
        $this->ensureOwnedByUser($notification);
        $type = $request->validate(['type' => 'required|in:income,expense'])['type'];

        DB::transaction(function () use ($notification, $type, $recorder) {
            // Dikunci supaya ketukan ganda tidak membuat dua transaksi.
            $locked = MoneyNotification::lockForUpdate()->findOrFail($notification->id);
            if ($locked->status === 'review') {
                $locked->type = $type;
                $recorder->createTransaction($locked);
            }
        });

        return redirect()->route('notifications.index')->with('success', 'Transaksi berhasil dicatat.');
    }

    public function dismiss(MoneyNotification $notification): RedirectResponse
    {
        $this->ensureOwnedByUser($notification);
        MoneyNotification::whereKey($notification->id)->where('status', 'review')->update(['status' => 'dismissed']);

        return redirect()->route('notifications.index')->with('success', 'Notifikasi diabaikan.');
    }
}
