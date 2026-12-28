<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NotificationRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function store(Request $request, NotificationRecorder $recorder): JsonResponse
    {
        $validated = $request->validate([
            'notifications' => 'required|array|max:50',
            'notifications.*.id' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'notifications.*.package' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.]+$/'],
            'notifications.*.title' => 'nullable|string|max:255',
            'notifications.*.text' => 'nullable|string|max:2000',
            // Jam lokal HP, sama seperti form transaksi.
            'notifications.*.posted_at' => 'required|date_format:Y-m-d H:i:s|after_or_equal:2000-01-01|before:2038-01-19',
        ]);

        $userId = $request->attributes->get('device')->user_id;
        $results = [];
        foreach ($validated['notifications'] as $notification) {
            $results[] = $recorder->record($userId, $notification);
        }

        return response()->json(['results' => $results]);
    }
}
