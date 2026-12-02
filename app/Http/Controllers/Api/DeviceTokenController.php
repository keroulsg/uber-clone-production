<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Stores push tokens per user. Sending pushes (FCM/APNs) is not wired yet: this is the registry only. */
class DeviceTokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|max:512', 'platform' => 'required|in:android,ios']);

        // A token belongs to whoever registered it last (shared phone, new login)
        DB::table('device_tokens')->upsert(
            [['user_id' => $request->user()->id, 'token' => $data['token'], 'platform' => $data['platform'], 'created_at' => now(), 'updated_at' => now()]],
            ['token'],
            ['user_id', 'platform', 'updated_at'],
        );

        return response()->json(['success' => true, 'message' => 'Device registered'], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|max:512']);
        DB::table('device_tokens')->where('user_id', $request->user()->id)->where('token', $data['token'])->delete();

        return response()->json(['success' => true, 'message' => 'Device removed']);
    }
}
