<?php

namespace App\Services;

use App\Models\MoneyNotification;
use App\Models\Transaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NotificationRecorder
{
    public function __construct(private NotificationParser $parser, private CategoryGuesser $guesser) {}

    /**
     * Simpan satu notifikasi. Hasil: recorded, review, duplicate, atau ignored.
     *
     * @param  array{id: string, package: string, title?: ?string, text?: ?string, posted_at: string}  $data
     */
    public function record(int $userId, array $data): string
    {
        $title = (string) ($data['title'] ?? '');
        $body = (string) ($data['text'] ?? '');
        $notification = new MoneyNotification([
            'user_id' => $userId,
            'external_id' => $data['id'],
            'app_package' => $data['package'],
            'posted_at' => $data['posted_at'],
        ]);

        $parsed = $this->parser->parse($notification->app_name, $title, $body);
        if ($parsed === null) {
            return 'ignored';
        }

        $notification->fill($parsed + [
            'title' => mb_substr(NotificationParser::mask($title), 0, 255),
            'body' => mb_substr(NotificationParser::mask($body), 0, 500),
        ]);

        if (MoneyNotification::where('user_id', $userId)->where('external_id', $data['id'])->exists()) {
            return 'duplicate';
        }

        if ($notification->status === 'recorded' && $this->looksRepeated($notification)) {
            $notification->fill([
                'status' => 'review',
                'reason' => 'Sama dengan transaksi lain dalam 2 menit: mungkin notifikasi ganda.',
            ]);
        }

        try {
            DB::transaction(function () use ($notification) {
                // Notifikasi dulu: kalau ID-nya sudah ada, transaksinya ikut batal.
                $notification->save();
                if ($notification->status === 'recorded') {
                    $this->createTransaction($notification);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return 'duplicate';
        }

        return $notification->status;
    }

    /** Buat transaksi dari notifikasi (otomatis, atau setelah ditinjau pengguna). */
    public function createTransaction(MoneyNotification $notification): Transaction
    {
        $text = $notification->note.' '.$notification->title.' '.$notification->body;
        $category = $this->guesser->guessOrDefault($notification->user_id, $notification->type, $text, $notification->note);

        $transaction = Transaction::create([
            'user_id' => $notification->user_id,
            'category_id' => $category->id,
            'type' => $notification->type,
            'amount' => $notification->amount,
            'note' => $notification->note,
            'transaction_date' => $notification->posted_at,
        ]);

        $notification->update(['transaction_id' => $transaction->id, 'status' => 'recorded', 'reason' => null]);

        return $transaction;
    }

    /** Satu pembayaran sering diberitakan dua aplikasi (mis. BCA mobile dan myBCA, Gojek dan GoPay). */
    private function looksRepeated(MoneyNotification $n): bool
    {
        $at = Carbon::parse($n->posted_at);

        return MoneyNotification::where('user_id', $n->user_id)
            ->where('type', $n->type)
            ->where('amount', $n->amount)
            ->where('status', 'recorded')
            ->whereBetween('posted_at', [$at->copy()->subMinutes(2), $at->copy()->addMinutes(2)])
            ->exists();
    }
}
