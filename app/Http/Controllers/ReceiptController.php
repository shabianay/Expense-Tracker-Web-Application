<?php

namespace App\Http\Controllers;

use App\Services\CategoryGuesser;
use App\Services\ReceiptParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReceiptController extends Controller
{
    /** Foto struk dibaca di perangkat; ke server hanya teksnya, dan tidak disimpan. */
    public function parse(Request $request, ReceiptParser $parser, CategoryGuesser $guesser): JsonResponse
    {
        $text = $request->validate(['text' => 'required|string|max:20000'])['text'];

        $receipt = $parser->parse($text);
        // Nama toko lebih menentukan daripada isi belanjaan ("roti" di minimarket tetap belanja).
        $merchant = (string) $receipt['merchant'];
        $category = $guesser->guess($this->getUserId(), 'expense', $merchant, $merchant)
            ?? $guesser->guess($this->getUserId(), 'expense', $text);

        return response()->json($receipt + ['category_id' => $category?->id]);
    }
}
