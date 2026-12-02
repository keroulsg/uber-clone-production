<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\IntercityRoute;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IntercityRouteController extends Controller
{
    /** Active routes with their fixed prices. Optional filter: origin_area_id. */
    public function index(Request $request): JsonResponse
    {
        $routes = IntercityRoute::with('originArea:id,name,governorate', 'vehicleType:id,name,slug')
            ->where('is_active', true)
            ->when($request->filled('origin_area_id'), fn ($q) => $q->where('origin_area_id', $request->integer('origin_area_id')))
            ->orderBy('destination_name')->get()
            ->map(fn (IntercityRoute $r) => [
                'id' => $r->id,
                'origin' => ['area_id' => $r->origin_area_id, 'name' => $r->originArea?->name],
                'destination' => ['name' => $r->destination_name, 'governorate' => $r->destination_governorate, 'lat' => (float) $r->destination_latitude, 'lng' => (float) $r->destination_longitude],
                'vehicle_type' => ['id' => $r->vehicle_type_id, 'name' => $r->vehicleType?->name, 'slug' => $r->vehicleType?->slug],
                'distance_km' => $r->distance_km !== null ? (float) $r->distance_km : null,
                'price' => (float) $r->price,
            ]);

        return response()->json(['success' => true, 'data' => $routes]);
    }

    /** A driver opts in or out of intercity trips. Off by default. */
    public function driverOptIn(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        $driver = Driver::where('user_id', $request->user()->id)->first();
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }
        $driver->update(['accepts_intercity' => $data['enabled']]);

        return response()->json(['success' => true, 'data' => ['accepts_intercity' => (bool) $driver->accepts_intercity]]);
    }
}
