<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverDebt;
use App\Models\IntercityBooking;
use App\Models\IntercityRoute;
use App\Models\IntercityTrip;
use App\Models\Setting;
use App\Services\DriverDebtService;
use App\Services\IntercityQuoteService;
use App\Services\IntercitySeatPricing;
use App\Services\LedgerPostingService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Intercity departures: shared seats and parcels. Whole-car trips stay on the normal ride flow. */
class IntercityTripController extends Controller
{
    private function fmt(IntercityTrip $t): array
    {
        return [
            'id' => $t->id, 'route_id' => $t->intercity_route_id,
            'origin' => $t->route?->originArea?->name, 'destination' => $t->route?->destination_name,
            'departs_at' => $t->departs_at->toIso8601String(),
            'seats_total' => $t->seats_total, 'seats_left' => max(0, $t->seats_total - $t->seats_booked),
            'price_per_seat' => (float) $t->price_per_seat,
            'parcel_slots_left' => max(0, $t->parcel_slots - $t->parcels_booked), 'parcel_price' => (float) $t->parcel_price,
            'status' => $t->status,
            'driver' => $t->driver ? ['name' => $t->driver->user?->name, 'rating' => $t->driver->rating ?? null] : null,
        ];
    }

    /** Open departures with seats or parcel space. Filters: route_id, origin_area_id, date. */
    public function index(Request $request): JsonResponse
    {
        $q = IntercityTrip::with('route.originArea', 'driver.user')->where('status', 'open')->where('departs_at', '>', now())
            ->when($request->filled('route_id'), fn ($q) => $q->where('intercity_route_id', $request->integer('route_id')))
            ->when($request->filled('origin_area_id'), fn ($q) => $q->whereHas('route', fn ($r) => $r->where('origin_area_id', $request->integer('origin_area_id'))))
            ->when($request->filled('date'), fn ($q) => $q->whereDate('departs_at', $request->input('date')))
            ->orderBy('departs_at')->limit(100)->get()
            ->filter(fn ($t) => $t->seats_booked < $t->seats_total || $t->parcels_booked < $t->parcel_slots);

        return response()->json(['success' => true, 'data' => $q->map(fn ($t) => $this->fmt($t))->values()]);
    }

    public function book(int $id, Request $request): JsonResponse
    {
        $d = $request->validate([
            'kind' => 'required|in:seat,parcel', 'seats' => 'nullable|integer|between:1,4',
            'payment_method' => 'required|in:cash,instapay',
            'receiver_name' => 'required_if:kind,parcel|nullable|string|max:120',
            'receiver_phone' => 'required_if:kind,parcel|nullable|string|max:32',
            'parcel_description' => 'required_if:kind,parcel|nullable|string|max:255',
            'parcel_weight_kg' => 'nullable|numeric|min:0.1|max:50',
        ]);
        $qty = $d['kind'] === 'seat' ? (int) ($d['seats'] ?? 1) : 1;

        try {
            $booking = DB::transaction(function () use ($id, $d, $qty, $request) {
                // Row lock: two riders cannot take the last seat. Rolls back on any failure.
                $trip = IntercityTrip::where('id', $id)->lockForUpdate()->first();
                if (! $trip || $trip->status !== 'open' || $trip->departs_at->isPast()) {
                    abort(response()->json(['success' => false, 'message' => 'This departure is not available'], 404));
                }
                if ((int) $trip->driver_id === (int) Driver::where('user_id', $request->user()->id)->value('id')) {
                    abort(response()->json(['success' => false, 'message' => 'You cannot book your own trip'], 422));
                }
                if ($d['payment_method'] === 'instapay' && ! Driver::where('id', $trip->driver_id)->value('payout_phone')) {
                    abort(response()->json(['success' => false, 'code' => 'INSTAPAY_NUMBER_MISSING', 'message' => 'This captain has no InstaPay number. Pay by cash.'], 422));
                }
                if ($d['kind'] === 'seat') {
                    if ($trip->seats_booked + $qty > $trip->seats_total) {
                        abort(response()->json(['success' => false, 'code' => 'NO_SEATS', 'message' => 'Not enough seats left'], 409));
                    }
                    $trip->seats_booked += $qty;
                    $price = bcmul((string) $trip->price_per_seat, (string) $qty, 2);
                } else {
                    if ($trip->parcels_booked + 1 > $trip->parcel_slots) {
                        abort(response()->json(['success' => false, 'code' => 'NO_PARCEL_SPACE', 'message' => 'No parcel space left'], 409));
                    }
                    $trip->parcels_booked += 1;
                    $price = (string) $trip->parcel_price;
                }
                $trip->save();

                return IntercityBooking::create([
                    'intercity_trip_id' => $trip->id, 'rider_id' => $request->user()->id, 'kind' => $d['kind'],
                    'quantity' => $qty, 'price' => $price, 'payment_method' => $d['payment_method'],
                    'receiver_name' => $d['receiver_name'] ?? null, 'receiver_phone' => $d['receiver_phone'] ?? null,
                    'parcel_description' => $d['parcel_description'] ?? null, 'parcel_weight_kg' => $d['parcel_weight_kg'] ?? null,
                ]);
            });
        } catch (QueryException $e) {
            // Lock wait timeout or deadlock: the transaction is already rolled back, nothing was booked.
            return response()->json(['success' => false, 'code' => 'BUSY', 'message' => 'Busy, please try again'], 409);
        }

        return response()->json(['success' => true, 'data' => $this->fmtBooking($booking->fresh())], 201);
    }

    private function fmtBooking(IntercityBooking $b): array
    {
        $trip = IntercityTrip::with('route.originArea', 'driver')->find($b->intercity_trip_id);

        return [
            'id' => $b->id, 'kind' => $b->kind, 'quantity' => $b->quantity, 'price' => (float) $b->price,
            'payment_method' => $b->payment_method, 'status' => $b->status,
            'instapay_number' => $b->payment_method === 'instapay' ? $trip?->driver?->payout_phone : null,
            'trip' => $trip ? ['id' => $trip->id, 'origin' => $trip->route?->originArea?->name, 'destination' => $trip->route?->destination_name, 'departs_at' => $trip->departs_at->toIso8601String()] : null,
            'receiver_name' => $b->receiver_name, 'receiver_phone' => $b->receiver_phone, 'parcel_description' => $b->parcel_description,
        ];
    }

    public function myBookings(Request $request): JsonResponse
    {
        $rows = IntercityBooking::where('rider_id', $request->user()->id)->orderByDesc('id')->limit(100)->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($b) => $this->fmtBooking($b))]);
    }

    /** Rider cancels up to 2 hours before departure. The seat goes back to the pool. */
    public function cancelBooking(int $id, Request $request): JsonResponse
    {
        return DB::transaction(function () use ($id, $request) {
            $b = IntercityBooking::where('id', $id)->where('rider_id', $request->user()->id)->lockForUpdate()->first();
            if (! $b) {
                return response()->json(['success' => false, 'message' => 'Booking not found'], 404);
            }
            $trip = IntercityTrip::where('id', $b->intercity_trip_id)->lockForUpdate()->first();
            if ($b->status !== 'confirmed') {
                return response()->json(['success' => false, 'message' => 'Already '.$b->status], 422);
            }
            if ($trip->departs_at->lt(now()->addHours(2))) {
                return response()->json(['success' => false, 'code' => 'TOO_LATE', 'message' => 'Cancellation closes 2 hours before departure'], 422);
            }
            $this->release($b, $trip);

            return response()->json(['success' => true]);
        });
    }

    private function release(IntercityBooking $b, IntercityTrip $trip): void
    {
        if ($b->kind === 'seat') {
            $trip->seats_booked = max(0, $trip->seats_booked - $b->quantity);
        } else {
            $trip->parcels_booked = max(0, $trip->parcels_booked - 1);
        }
        $trip->save();
        $b->update(['status' => 'cancelled', 'cancelled_at' => now()]);
    }

    // ---- Driver side ----

    private function driver(Request $request): ?Driver
    {
        return Driver::where('user_id', $request->user()->id)->first();
    }

    public function driverCreate(Request $request): JsonResponse
    {
        $driver = $this->driver($request);
        if (! $driver || ! $driver->accepts_intercity) {
            return response()->json(['success' => false, 'message' => 'Turn on intercity trips first'], 422);
        }
        $seatPricing = app(IntercitySeatPricing::class);
        $d = $request->validate([
            'intercity_route_id' => 'required|exists:intercity_routes,id', 'departs_at' => 'required|date|after:+1 hour',
            'seats_total' => 'required|integer|between:1,'.$seatPricing->maxSeats(),
            // price_per_seat is accepted from older app builds but never used: the server sets it below.
            'price_per_seat' => 'nullable|numeric',
            'parcel_slots' => 'nullable|integer|between:0,20', 'parcel_price' => 'nullable|numeric|min:0|max:2000',
        ]);
        $route = IntercityRoute::with('vehicleType')->findOrFail($d['intercity_route_id']);

        // The whole-car fare is what a seat is compared against, and what a seat share is taken from.
        $carFare = (float) $route->price;
        if ($route->vehicleType && $route->distance_km) {
            $quote = app(IntercityQuoteService::class)->priceStored($route->vehicleType, $route);
            $carFare = (float) ($quote['fare'] ?? $carFare);
        }

        // The owner's rule: the fare is split across the seats sold, so the captain collects the full fare.
        // The captain does not price seats. Anything he sends is dropped here, and the price in the
        // response is the one the server worked out, so the app can show it back to him.
        $clientPrice = $request->filled('price_per_seat') ? (float) $request->input('price_per_seat') : null;
        $resolved = $seatPricing->resolve($carFare, (int) $d['seats_total']);
        if ($resolved['error'] !== null) {
            return response()->json(['success' => false, 'message' => $resolved['error']], 422);
        }
        $d['price_per_seat'] = $resolved['price'];

        $t = IntercityTrip::create($d + ['driver_id' => $driver->id])->refresh();

        return response()->json(['success' => true, 'data' => $this->fmt($t->load('route.originArea', 'driver.user')) + [
            'whole_car_price' => round($carFare, 2),
            'seat_pricing' => 'split_by_seats',
            'seat_price_set_by' => 'server',
            'client_price_ignored' => $clientPrice !== null && abs($clientPrice - (float) $resolved['price']) > 0.009,
            'seat_split' => $seatPricing->split($carFare, (int) $d['seats_total']),
        ]], 201);
    }

    public function driverIndex(Request $request): JsonResponse
    {
        $driver = $this->driver($request);
        $rows = IntercityTrip::with('route.originArea', 'driver.user', 'bookings')->where('driver_id', $driver?->id)->orderByDesc('departs_at')->limit(50)->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($t) => $this->fmt($t) + [
            'bookings' => $t->bookings->where('status', 'confirmed')->map(fn ($b) => ['id' => $b->id, 'kind' => $b->kind, 'quantity' => $b->quantity, 'price' => (float) $b->price, 'payment_method' => $b->payment_method, 'receiver_name' => $b->receiver_name, 'receiver_phone' => $b->receiver_phone])->values(),
        ])]);
    }

    public function driverCancel(int $id, Request $request): JsonResponse
    {
        return DB::transaction(function () use ($id, $request) {
            $t = IntercityTrip::where('id', $id)->where('driver_id', $this->driver($request)?->id)->lockForUpdate()->first();
            if (! $t || $t->status !== 'open') {
                return response()->json(['success' => false, 'message' => 'Trip not found or closed'], 404);
            }
            foreach ($t->bookings()->where('status', 'confirmed')->get() as $b) {
                $b->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            }
            $t->update(['status' => 'cancelled', 'seats_booked' => 0, 'parcels_booked' => 0]);

            return response()->json(['success' => true]);
        });
    }

    public function driverComplete(int $id, Request $request): JsonResponse
    {
        return DB::transaction(function () use ($id, $request) {
            $t = IntercityTrip::with('driver')->where('id', $id)->where('driver_id', $this->driver($request)?->id)->lockForUpdate()->first();
            if (! $t || $t->status !== 'open') {
                return response()->json(['success' => false, 'message' => 'Trip not found or closed'], 404);
            }
            $rate = (float) (Setting::cached('intercity_commission_rate', 10)) / 100;
            $dUser = (int) ($t->driver?->user_id ?? 0);
            foreach ($t->bookings()->where('status', 'confirmed')->get() as $b) {
                $total = (string) $b->price;
                $comm = bcmul($total, (string) $rate, 2);
                $j = app(LedgerPostingService::class);
                $held = "cash_held_by_driver:{$dUser}";
                $j->post("intercity-booking-{$b->id}", "Intercity {$b->kind} booking #{$b->id} collected by captain", [
                    ['account' => $held, 'type' => 'asset', 'debit' => $total, 'user_id' => $dUser ?: null],
                    ['account' => 'platform_commission', 'type' => 'revenue', 'credit' => $comm],
                    ['account' => "driver_earnings:{$dUser}", 'type' => 'liability', 'credit' => bcsub($total, $comm, 2), 'user_id' => $dUser ?: null],
                ], 'intercity_booking', $b->id);
                $j->post("intercity-booking-{$b->id}-driver-share", "Intercity booking #{$b->id} captain keeps his share", [
                    ['account' => "driver_earnings:{$dUser}", 'type' => 'liability', 'debit' => bcsub($total, $comm, 2), 'user_id' => $dUser ?: null],
                    ['account' => $held, 'type' => 'asset', 'credit' => bcsub($total, $comm, 2), 'user_id' => $dUser ?: null],
                ], 'intercity_booking', $b->id);
                // The captain holds the money, so the commission is owed like on a normal ride (counts toward the account lock)
                DriverDebt::create(['driver_id' => $t->driver_id, 'ride_id' => null, 'type' => 'commission', 'amount' => $comm]);
                $b->update(['status' => 'completed']);
            }
            if ($t->driver) {
                app(DriverDebtService::class)->refreshDriverState($t->driver);
            }
            $t->update(['status' => 'completed']);

            return response()->json(['success' => true]);
        });
    }
}
