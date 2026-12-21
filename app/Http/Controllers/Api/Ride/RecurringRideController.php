<?php

namespace App\Http\Controllers\Api\Ride;

use App\Enums\RideStatus;
use App\Http\Controllers\Controller;
use App\Models\RecurringRide;
use App\Models\Ride;
use App\Services\Payments\PaymentMethods;
use App\Services\RecurringRideService;
use App\Services\ServiceAreaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecurringRideController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => RecurringRide::where('rider_id', $request->user()->id)->where('is_active', true)->orderBy('id')->get()]);
    }

    public function store(Request $request, RecurringRideService $svc): JsonResponse
    {
        $d = $request->validate([
            'pickup_latitude' => 'required|numeric|between:-90,90', 'pickup_longitude' => 'required|numeric|between:-180,180', 'pickup_address' => 'required|string|max:500',
            'destination_latitude' => 'required|numeric|between:-90,90', 'destination_longitude' => 'required|numeric|between:-180,180', 'destination_address' => 'required|string|max:500',
            'vehicle_type_id' => 'required|exists:vehicle_types,id',
            'payment_method' => ['nullable', 'in:'.implode(',', PaymentMethods::available() ?: [PaymentMethods::CASH])],
            'frequency' => 'required|in:daily,weekly',
            'weekdays' => 'required_if:frequency,weekly|nullable|array|min:1',
            'weekdays.*' => 'integer|between:0,6',
            'time_of_day' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'starts_on' => 'nullable|date',
            'ends_on' => 'nullable|date|after_or_equal:starts_on',
        ]);
        $areas = app(ServiceAreaService::class);
        foreach (['pickup', 'destination'] as $p) {
            if (! $areas->contains((float) $d["{$p}_latitude"], (float) $d["{$p}_longitude"])) {
                return response()->json(['success' => false, 'error_code' => 'OUTSIDE_SERVICE_AREA', 'message' => ucfirst($p).' is outside our service area (Cairo and Giza).'], 422);
            }
        }
        if (RecurringRide::where('rider_id', $request->user()->id)->where('is_active', true)->count() >= 5) {
            return response()->json(['success' => false, 'error_code' => 'TOO_MANY_RECURRING', 'message' => 'You can have up to 5 recurring rides.'], 422);
        }

        $t = RecurringRide::create($d + [
            'rider_id' => $request->user()->id,
            'payment_method' => $d['payment_method'] ?? config('payments.default_method', 'cash'),
            'weekdays' => $d['frequency'] === 'weekly' ? array_values(array_unique(array_map('intval', $d['weekdays']))) : null,
            'starts_on' => $d['starts_on'] ?? now(RecurringRideService::TZ)->toDateString(),
        ]);
        $svc->generate($t);

        return response()->json(['success' => true, 'data' => $t->fresh(), 'scheduled_rides' => $t->rides()->count()], 201);
    }

    /** Stops the series and cancels its upcoming scheduled rides. Trips already searching or running are untouched. */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $t = RecurringRide::where('id', $id)->where('rider_id', $request->user()->id)->first();
        if (! $t) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }
        $t->update(['is_active' => false]);
        $n = Ride::where('recurring_ride_id', $t->id)->where('status', RideStatus::Scheduled)
            ->update(['status' => RideStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => 'rider', 'cancellation_reason' => 'Recurring ride stopped']);

        return response()->json(['success' => true, 'cancelled_rides' => $n]);
    }
}
