<?php

namespace App\Http\Controllers;

use App\Services\CategoryGuesser;
use App\Services\ReceiptParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReceiptController extends Controller
{
    /** Foto struk dibaca di perangkat; ke server hanya teksnya (beberapa pembacaan), dan tidak disimpan. */
    public function parse(Request $request, ReceiptParser $parser, CategoryGuesser $guesser): JsonResponse
    {
        $data = $request->validate([
            'texts' => 'required_without:text|array|max:12',
            'texts.*' => 'required|string|max:20000',
            'text' => 'required_without:texts|string|max:20000', // halaman lama yang masih terbuka
        ]);
        $texts = $data['texts'] ?? [$data['text']];

        $receipt = $parser->parseReadings($texts);
        // Nama toko lebih menentukan daripada isi belanjaan ("roti" di minimarket tetap belanja).
        $merchant = (string) $receipt['merchant'];
        $category = $guesser->guess($this->getUserId(), 'expense', $merchant, $merchant)
            ?? $guesser->guess($this->getUserId(), 'expense', $texts[0]);

        return response()->json($receipt + ['category_id' => $category?->id]);
    }
}
