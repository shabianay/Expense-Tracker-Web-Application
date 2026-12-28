<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoneyNotification extends Model
{
    protected $fillable = [
        'user_id', 'transaction_id', 'external_id', 'app_package', 'title', 'body',
        'type', 'amount', 'note', 'status', 'reason', 'posted_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'posted_at' => 'datetime',
    ];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function getAppNameAttribute(): string
    {
        // config('money_apps.com.bca') tidak bisa: titik di nama paket dibaca sebagai array bertingkat.
        return config('money_apps')[$this->app_package] ?? $this->app_package;
    }
}
