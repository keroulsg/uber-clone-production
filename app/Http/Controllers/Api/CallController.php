<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CallSession;
use App\Models\Ride;
use App\Services\CallService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** In-app voice call: start it from the ride, then swap the WebRTC offer, answer and candidates. */
class CallController extends Controller
{
    public function __construct(private CallService $calls) {}

    public function start(int $id, Request $request): JsonResponse
    {
        $ride = Ride::with('driver.user')->find($id);
        if (! $ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        try {
            $session = $this->calls->start($ride, $request->user());
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return response()->json(['success' => true, 'data' => $this->calls->state($session, $request->user())]);
    }

    public function show(int $id, Request $request): JsonResponse
    {
        $session = CallSession::find($id);
        if (! $session) {
            return response()->json(['success' => false, 'message' => 'Call not found'], 404);
        }

        try {
            return response()->json(['success' => true, 'data' => $this->calls->state($session, $request->user())]);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }
    }

    public function offer(int $id, Request $request): JsonResponse
    {
        return $this->signal($id, $request, 'offer');
    }

    public function answer(int $id, Request $request): JsonResponse
    {
        return $this->signal($id, $request, 'answer');
    }

    public function candidate(int $id, Request $request): JsonResponse
    {
        return $this->signal($id, $request, 'candidate');
    }

    public function end(int $id, Request $request): JsonResponse
    {
        $session = CallSession::find($id);
        if (! $session) {
            return response()->json(['success' => false, 'message' => 'Call not found'], 404);
        }

        try {
            $session = $this->calls->end($session, $request->user());
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return response()->json(['success' => true, 'message' => 'Call ended', 'data' => $this->calls->state($session, $request->user())]);
    }

    private function signal(int $id, Request $request, string $kind): JsonResponse
    {
        $request->validate(['sdp' => 'nullable|array', 'candidate' => 'nullable|array']);

        $session = CallSession::find($id);
        if (! $session) {
            return response()->json(['success' => false, 'message' => 'Call not found'], 404);
        }

        try {
            $session = match ($kind) {
                'offer' => $this->calls->offer($session, $request->user(), (array) $request->input('sdp', [])),
                'answer' => $this->calls->answer($session, $request->user(), (array) $request->input('sdp', [])),
                default => $this->calls->candidate($session, $request->user(), (array) $request->input('candidate', [])),
            };
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return response()->json(['success' => true, 'data' => $this->calls->state($session, $request->user())]);
    }

    private function fail(\RuntimeException $e): JsonResponse
    {
        $code = $e->getCode();
        if ($code < 100 || $code >= 600) {
            $code = 400;
        }

        return response()->json([
            'success' => false,
            'error_code' => $code === 503 ? 'CALLING_UNAVAILABLE' : 'CALL_FAILED',
            'message' => $e->getMessage(),
        ], $code);
    }
}
