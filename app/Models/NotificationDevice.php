<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** HP Android yang boleh mengirim notifikasi uang ke akun ini. */
class NotificationDevice extends Model
{
    protected $fillable = ['user_id', 'install_id', 'name', 'token_hash', 'last_used_at'];

    protected $hidden = ['token_hash'];

    protected $casts = ['last_used_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
