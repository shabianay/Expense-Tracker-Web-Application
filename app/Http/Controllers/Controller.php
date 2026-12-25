<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;

abstract class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    protected function getUserId(): int
    {
        return (int) auth()->id();
    }

    /**
     * Hentikan request kalau data bukan milik pengguna yang login.
     * Balas 404 (bukan 403) agar keberadaan data milik orang lain tidak ketahuan.
     */
    protected function ensureOwnedByUser(Model $model): void
    {
        abort_unless((int) $model->user_id === $this->getUserId(), 404);
    }
}
