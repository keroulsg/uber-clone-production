<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\RiderPenalty;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rider cancellation fees owed, and captain document expiry dates. */
class ComplianceController extends Controller
{
    public function myPenalties(Request $request): JsonResponse
    {
        $rows = RiderPenalty::where('rider_id', $request->user()->id)->orderByDesc('id')->limit(50)->get();

        return response()->json(['success' => true, 'data' => [
            'owed' => (float) $rows->where('status', 'pending')->sum('amount'),
            'items' => $rows->map(fn ($p) => ['id' => $p->id, 'ride_id' => $p->ride_id, 'amount' => (float) $p->amount, 'reason' => $p->reason, 'status' => $p->status, 'created_at' => $p->created_at?->toIso8601String()]),
        ]]);
    }

    public function adminPenalties(Request $request): JsonResponse
    {
        $rows = RiderPenalty::when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))->orderByDesc('id')->limit(200)->get()
            ->map(function (RiderPenalty $penalty) {
                // reason_ar is a label for the admin screen; the stored reason is untouched.
                $penalty->setAttribute(
                    'reason_ar',
                    config('arabic_labels.cancellation_reasons.'.$penalty->reason)
                );

                return $penalty;
            });

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** Admin marks a fee as collected (paid outside the app) or waived. */
    public function adminSettlePenalty(int $id, Request $request): JsonResponse
    {
        $d = $request->validate(['status' => 'required|in:collected,waived']);
        $p = RiderPenalty::findOrFail($id);
        if ($p->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'Already '.$p->status], 422);
        }
        $p->update(['status' => $d['status'], 'settled_at' => now()]);

        return response()->json(['success' => true, 'data' => $p->fresh()]);
    }

    public function setExpiry(Request $request): JsonResponse
    {
        $d = $request->validate([
            'license_expires_at' => 'nullable|date|after:2000-01-01|before:2100-01-01',
            'vehicle_registration_expires_at' => 'nullable|date|after:2000-01-01|before:2100-01-01',
            'insurance_expires_at' => 'nullable|date|after:2000-01-01|before:2100-01-01',
        ]);
        $driver = Driver::where('user_id', $request->user()->id)->first();
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }
        $driver->update($d);

        return response()->json(['success' => true, 'data' => $this->expiry($driver->fresh())]);
    }

    public function myExpiry(Request $request): JsonResponse
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        return response()->json(['success' => (bool) $driver, 'data' => $driver ? $this->expiry($driver) : null], $driver ? 200 : 404);
    }

    private function expiry(Driver $d): array
    {
        $out = [];
        foreach (['license_expires_at', 'vehicle_registration_expires_at', 'insurance_expires_at'] as $c) {
            $out[$c] = $d->{$c}?->toDateString();
            $out[str_replace('_expires_at', '_days_left', $c)] = $d->{$c} ? (int) round(now('Africa/Cairo')->startOfDay()->diffInDays(Carbon::parse($d->{$c}->toDateString(), 'Africa/Cairo')->startOfDay(), false)) : null;
        }

        return $out;
    }

    /** Admin: captains with a document expiring within N days (default 30) or already expired. */
    public function adminExpiring(Request $request): JsonResponse
    {
        $limit = now()->addDays($request->integer('days', 30))->toDateString();
        $rows = Driver::with('user:id,name,phone')->where(function ($q) use ($limit) {
            foreach (['license_expires_at', 'vehicle_registration_expires_at', 'insurance_expires_at'] as $c) {
                $q->orWhere($c, '<=', $limit);
            }
        })->limit(200)->get()->map(fn ($d) => ['driver_id' => $d->id, 'name' => $d->user?->name, 'phone' => $d->user?->phone] + $this->expiry($d));

        return response()->json(['success' => true, 'data' => $rows]);
    }
}
