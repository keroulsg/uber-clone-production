<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\TourBooking;
use App\Models\TourPackage;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tourism and VIP packages. Price comes from the package, never from the client. */
class TourController extends Controller
{
    private function pkg(TourPackage $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'name_ar' => $p->name_ar, 'description' => $p->description, 'type' => $p->type,
            'vehicle_type_id' => $p->vehicle_type_id, 'vehicle_spec' => $p->vehicle_spec,
            'fixed_price' => $p->fixed_price !== null ? (float) $p->fixed_price : null,
            'price_per_hour' => $p->price_per_hour !== null ? (float) $p->price_per_hour : null,
            'min_hours' => $p->min_hours, 'max_hours' => $p->max_hours,
            'min_advance_hours' => $p->min_advance_hours, 'max_passengers' => $p->max_passengers, 'is_active' => (bool) $p->is_active,
        ];
    }

    private function booking(TourBooking $b): array
    {
        $b->loadMissing('package', 'driver.user', 'driver.vehicles');
        $v = $b->driver?->vehicles?->first();

        return [
            'id' => $b->id, 'package' => $b->package?->name, 'starts_at' => $b->starts_at->toIso8601String(), 'hours' => $b->hours,
            'passengers' => $b->passengers, 'pickup_address' => $b->pickup_address, 'notes' => $b->notes,
            'price' => (float) $b->price, 'payment_method' => $b->payment_method, 'status' => $b->status,
            'driver' => $b->driver ? ['name' => $b->driver->user?->name, 'instapay_number' => $b->payment_method === 'instapay' ? $b->driver->payout_phone : null] : null,
        ];
    }

    public function packages(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => TourPackage::where('is_active', true)->orderBy('id')->get()->map(fn ($p) => $this->pkg($p))]);
    }

    public function book(Request $request): JsonResponse
    {
        $d = $request->validate([
            'tour_package_id' => 'required|exists:tour_packages,id', 'starts_at' => 'required|date',
            'hours' => 'nullable|integer|min:1|max:24', 'passengers' => 'required|integer|min:1|max:20',
            'pickup_address' => 'required|string|max:255', 'notes' => 'nullable|string|max:255',
            'payment_method' => 'required|in:cash,instapay',
        ]);
        $p = TourPackage::where('id', $d['tour_package_id'])->where('is_active', true)->first();
        if (! $p) {
            return response()->json(['success' => false, 'message' => 'Package not available'], 404);
        }
        $start = Carbon::parse($d['starts_at']);
        if ($start->lt(now()->addHours($p->min_advance_hours))) {
            return response()->json(['success' => false, 'code' => 'TOO_SOON', 'message' => "Book at least {$p->min_advance_hours} hours ahead"], 422);
        }
        if ($d['passengers'] > $p->max_passengers) {
            return response()->json(['success' => false, 'message' => "Up to {$p->max_passengers} passengers"], 422);
        }
        $hours = null;
        if ($p->type === 'hourly') {
            $hours = (int) ($d['hours'] ?? $p->min_hours);
            if ($hours < $p->min_hours || $hours > $p->max_hours) {
                return response()->json(['success' => false, 'message' => "Hours must be {$p->min_hours} to {$p->max_hours}"], 422);
            }
            $price = bcmul((string) $p->price_per_hour, (string) $hours, 2);
        } else {
            $price = (string) $p->fixed_price;
        }
        $b = TourBooking::create([
            'tour_package_id' => $p->id, 'rider_id' => $request->user()->id, 'starts_at' => $start, 'hours' => $hours,
            'passengers' => $d['passengers'], 'pickup_address' => $d['pickup_address'], 'notes' => $d['notes'] ?? null,
            'price' => $price, 'payment_method' => $d['payment_method'],
        ]);

        return response()->json(['success' => true, 'data' => $this->booking($b)], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        $rows = TourBooking::where('rider_id', $request->user()->id)->orderByDesc('id')->limit(50)->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($b) => $this->booking($b))]);
    }

    public function cancel(int $id, Request $request): JsonResponse
    {
        $b = TourBooking::where('id', $id)->where('rider_id', $request->user()->id)->first();
        if (! $b) {
            return response()->json(['success' => false, 'message' => 'Booking not found'], 404);
        }
        if (! in_array($b->status, ['requested', 'confirmed'], true) || $b->starts_at->lt(now()->addHours(6))) {
            return response()->json(['success' => false, 'message' => 'This booking can no longer be cancelled in the app'], 422);
        }
        $b->update(['status' => 'cancelled']);

        return response()->json(['success' => true]);
    }

    public function driverMine(Request $request): JsonResponse
    {
        $id = Driver::where('user_id', $request->user()->id)->value('id');
        $rows = TourBooking::where('driver_id', $id)->whereIn('status', ['confirmed', 'completed'])->orderBy('starts_at')->limit(50)->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($b) => $this->booking($b))]);
    }

    // ---- Admin ----

    private function rules(bool $create): array
    {
        $r = $create ? 'required' : 'sometimes';

        return [
            'name' => "$r|string|max:120", 'name_ar' => 'nullable|string|max:120', 'description' => 'nullable|string|max:2000',
            'type' => "$r|in:fixed_route,hourly", 'vehicle_type_id' => "$r|exists:vehicle_types,id", 'vehicle_spec' => 'nullable|string|max:255',
            'fixed_price' => 'nullable|numeric|min:1', 'price_per_hour' => 'nullable|numeric|min:1',
            'min_hours' => 'nullable|integer|min:1|max:24', 'max_hours' => 'nullable|integer|min:1|max:24',
            'min_advance_hours' => 'nullable|integer|min:0|max:720', 'max_passengers' => 'nullable|integer|min:1|max:20', 'is_active' => 'nullable|boolean',
        ];
    }

    public function adminPackages(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => TourPackage::orderBy('id')->get()->map(fn ($p) => $this->pkg($p))]);
    }

    public function adminStore(Request $request): JsonResponse
    {
        $d = $request->validate($this->rules(true));
        if (($d['type'] === 'fixed_route' && empty($d['fixed_price'])) || ($d['type'] === 'hourly' && empty($d['price_per_hour']))) {
            return response()->json(['success' => false, 'message' => 'Set fixed_price for fixed_route or price_per_hour for hourly'], 422);
        }

        return response()->json(['success' => true, 'data' => $this->pkg(TourPackage::create($d))], 201);
    }

    public function adminUpdate(int $id, Request $request): JsonResponse
    {
        $p = TourPackage::findOrFail($id);
        $p->update($request->validate($this->rules(false)));

        return response()->json(['success' => true, 'data' => $this->pkg($p->fresh())]);
    }

    public function adminBookings(Request $request): JsonResponse
    {
        $rows = TourBooking::when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))->orderByDesc('id')->limit(100)->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($b) => $this->booking($b) + ['rider_id' => $b->rider_id])]);
    }

    /** Admin confirms a booking and assigns an approved driver. */
    public function adminAssign(int $id, Request $request): JsonResponse
    {
        $d = $request->validate(['driver_id' => 'required|exists:drivers,id']);
        $b = TourBooking::findOrFail($id);
        $driver = Driver::findOrFail($d['driver_id']);
        if (! $driver->is_approved || $driver->status !== 'approved') {
            return response()->json(['success' => false, 'message' => 'Driver is not approved'], 422);
        }
        if (! in_array($b->status, ['requested', 'confirmed'], true)) {
            return response()->json(['success' => false, 'message' => 'Booking is '.$b->status], 422);
        }
        $b->update(['driver_id' => $driver->id, 'status' => 'confirmed']);

        return response()->json(['success' => true, 'data' => $this->booking($b->fresh())]);
    }

    public function adminComplete(int $id): JsonResponse
    {
        $b = TourBooking::findOrFail($id);
        if ($b->status !== 'confirmed') {
            return response()->json(['success' => false, 'message' => 'Only confirmed bookings can be completed'], 422);
        }
        $b->update(['status' => 'completed']);

        return response()->json(['success' => true]);
    }
}
