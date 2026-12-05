<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\RideStatus;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\Ride;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Women's mode and family rides: how many were asked for, how they ended, and who can serve them. */
class AdminWomenModeController extends Controller
{
    public function stats(Request $request): JsonResponse
    {
        $days = min(90, max(1, $request->integer('days', 30)));
        $since = now()->subDays($days);

        $base = Ride::where('women_mode', true)->where('created_at', '>=', $since);

        $asked = (clone $base)->count();
        $matchedFemale = (clone $base)->where('gender_match_state', 'matched_female')->count();
        $matchedMale = (clone $base)->where('gender_match_state', 'matched_male_consented')->count();
        $consentAsked = (clone $base)->whereNotNull('consent_requested_at')->count();
        $cancelled = (clone $base)->whereIn('status', [
            RideStatus::Cancelled,
            RideStatus::CancelledByRider,
            RideStatus::CancelledByDriver,
        ])->count();
        $family = (clone $base)->where('with_children', true)->count();
        $withSeat = (clone $base)->where('child_seat_required', true)->count();

        $waits = (clone $base)->whereNotNull('consent_requested_at')->get(['created_at', 'consent_requested_at'])
            ->map(fn (Ride $r) => abs($r->created_at->diffInSeconds($r->consent_requested_at)));

        $unaccompanied = (clone $base)->where('unaccompanied_child', true)->count();
        $awaitingPickup = Ride::where('unaccompanied_child', true)->whereNull('pickup_code_verified_at')->where('status', RideStatus::DriverArrived)->count();
        $stopsPending = Ride::where('unaccompanied_child', true)->where('stop_request_state', 'pending')->count();

        $recent = (clone $base)->with('rider:id,name,phone')->latest()->take(20)->get()->map(fn (Ride $r) => [
            'id' => (string) $r->id,
            'booking_id' => $r->booking_id,
            'rider' => $r->rider?->name,
            'status' => $r->status instanceof \BackedEnum ? $r->status->value : $r->status,
            'state' => $r->gender_match_state,
            'male_captain_consent' => (bool) $r->male_captain_consent,
            'with_children' => (bool) $r->with_children,
            'child_seat_required' => (bool) $r->child_seat_required,
            'driver_id' => $r->driver_id,
            'created_at' => $r->created_at?->toIso8601String(),
        ]);

        return response()->json(['success' => true, 'data' => [
            'window_days' => $days,
            'asked' => $asked,
            'matched_female' => $matchedFemale,
            'matched_male_with_consent' => $matchedMale,
            'awaiting_consent_now' => Ride::where('women_mode', true)->where('gender_match_state', 'awaiting_consent')->count(),
            'cancelled' => $cancelled,
            'consent_asked' => $consentAsked,
            'average_seconds_to_consent_question' => $waits->isEmpty() ? null : (int) round($waits->avg()),
            'family_rides' => $family,
            'unaccompanied_rides' => $unaccompanied,
            'unaccompanied_awaiting_pickup_code' => $awaitingPickup,
            'child_stops_pending' => $stopsPending,
            'child_seat_required' => $withSeat,
            'female_captains_approved' => Driver::where('female_only', true)->whereNotNull('women_mode_approved_at')->count(),
            'captains_with_child_seat' => Driver::where('has_child_seat', true)->count(),
            'recent' => $recent,
        ]]);
    }

    /** Child rides for the support desk: who is travelling, which codes are confirmed, any stop asked for. */
    public function childRides(Request $request): JsonResponse
    {
        $days = min(90, max(1, $request->integer('days', 30)));
        $query = Ride::where('unaccompanied_child', true)
            ->where('created_at', '>=', now()->subDays($days))
            ->with('rider:id,name,phone', 'driver.user:id,name,phone');

        $state = (string) $request->input('state', '');
        if ($state !== '' && $state !== 'all') {
            $query->where('status', $state);
        }

        $rides = $query->latest()->take(50)->get()->map(fn (Ride $r) => [
            'id' => (string) $r->id,
            'booking_id' => $r->booking_id,
            'guardian' => $r->rider?->name,
            'guardian_phone' => $r->rider?->phone,
            'passenger' => $r->child_passenger_name,
            'passenger_age' => $r->child_passenger_age,
            'status' => $r->status instanceof \BackedEnum ? $r->status->value : $r->status,
            'captain' => $r->driver?->user?->name,
            'captain_phone' => $r->driver?->user?->phone,
            'gender_match' => $r->gender_match_state,
            'pickup_confirmed' => $r->pickup_code_verified_at !== null,
            'dropoff_confirmed' => $r->dropoff_code_verified_at !== null,
            'stop_state' => $r->stop_request_state,
            'stop_reason' => $r->stop_request_reason,
            'pickup_address' => $r->pickup_address,
            'destination_address' => $r->destination_address,
            'created_at' => $r->created_at?->toIso8601String(),
        ]);

        return response()->json(['success' => true, 'data' => [
            'window_days' => $days,
            'count' => $rides->count(),
            'rides' => $rides,
        ]]);
    }
}
