<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\IntercityRoute;
use App\Models\VehicleType;
use App\Services\IntercityQuoteService;
use App\Services\IntercitySeatPricing;
use App\Services\Routing\StraightLineRouting;
use App\Services\ServiceAreaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IntercityRouteController extends Controller
{
    /** Active routes with the fare the rider would actually pay. By default that is calculated from distance and time, not the stored price. Optional filter: origin_area_id. */
    public function index(Request $request, IntercityQuoteService $quotes, IntercitySeatPricing $seatPricing): JsonResponse
    {
        $routes = IntercityRoute::with('originArea:id,name,governorate', 'vehicleType:id,name,slug')
            ->where('is_active', true)
            ->when($request->filled('origin_area_id'), fn ($q) => $q->where('origin_area_id', $request->integer('origin_area_id')))
            ->orderBy('destination_name')->get()
            ->map(function (IntercityRoute $r) use ($quotes, $seatPricing) {
                $est = $r->distance_km && $r->vehicleType ? $quotes->priceStored($r->vehicleType, $r) : [];
                $carFare = (float) ($est['fare'] ?? $r->price);

                return [
                    'id' => $r->id,
                    'origin' => [
                        'area_id' => $r->origin_area_id,
                        'name' => $r->originArea?->name,
                        'name_ar' => self::areaLabelAr($r->originArea?->name),
                    ],
                    'destination' => [
                        'name' => $r->destination_name,
                        'name_ar' => self::areaLabelAr($r->destination_name),
                        'governorate' => $r->destination_governorate,
                        'lat' => (float) $r->destination_latitude,
                        'lng' => (float) $r->destination_longitude,
                    ],
                    'vehicle_type' => [
                        'id' => $r->vehicle_type_id,
                        'name' => $r->vehicleType?->name,
                        'name_ar' => self::vehicleClassAr($r->vehicleType?->name),
                        'slug' => $r->vehicleType?->slug,
                    ],
                    'distance_km' => $r->distance_km !== null ? (float) $r->distance_km : null,
                    'duration_min' => $est['duration_min'] ?? null,
                    'price' => $est['fare'] ?? (float) $r->price,
                    'price_source' => $est['price_source'] ?? 'route',
                    'price_is_fixed' => in_array($est['price_source'] ?? 'route', ['route', 'route_minimum'], true),
                    'stored_price' => (float) $r->price,
                    'route_provider' => $est['route_provider'] ?? null,
                    // What one shared seat would cost on this route, from the admin's seat pricing method
                    'suggested_seat_price' => $seatPricing->suggest($carFare),
                    'seat_pricing' => 'split_by_seats',
                    'max_seats' => $seatPricing->maxSeats(),
                ];
            });

        return response()->json(['success' => true, 'data' => $routes]);
    }

    /** Live quote from the real road distance: a listed route (intercity_route_id) or any destination in Egypt. */
    /**
     * The Arabic name of a city or area. The database keeps the English name; this only
     * labels it. Destinations carry their own name_ar; anything else comes from the labels map.
     */
    public static function areaLabelAr(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        foreach (config('intercity_destinations', []) as $city) {
            if (($city['name'] ?? null) === $name && ! empty($city['name_ar'])) {
                return $city['name_ar'];
            }
        }

        return config('arabic_labels.areas.'.$name) ?? null;
    }

    public static function vehicleClassAr(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        return config('arabic_labels.vehicle_classes.'.$name) ?? null;
    }

    public function estimate(Request $request, IntercityQuoteService $quotes): JsonResponse
    {
        $data = $request->validate([
            'pickup_latitude' => 'required|numeric|between:-90,90', 'pickup_longitude' => 'required|numeric|between:-180,180',
            'intercity_route_id' => 'nullable|exists:intercity_routes,id',
            'destination_latitude' => 'required_without:intercity_route_id|nullable|numeric|between:-90,90',
            'destination_longitude' => 'required_without:intercity_route_id|nullable|numeric|between:-180,180',
            'vehicle_type_id' => 'required_without:intercity_route_id|nullable|exists:vehicle_types,id',
        ]);
        $route = ! empty($data['intercity_route_id']) ? IntercityRoute::with('vehicleType')->find($data['intercity_route_id']) : null;
        if ($route && ! $route->is_active) {
            return response()->json(['success' => false, 'error_code' => 'ROUTE_UNAVAILABLE', 'message' => 'This route is not available'], 422);
        }
        $type = $route ? $route->vehicleType : VehicleType::query()->find((int) $data['vehicle_type_id']);
        $dLat = $route ? (float) $route->destination_latitude : (float) $data['destination_latitude'];
        $dLng = $route ? (float) $route->destination_longitude : (float) $data['destination_longitude'];
        if ($err = $this->checkTrip((float) $data['pickup_latitude'], (float) $data['pickup_longitude'], $dLat, $dLng)) {
            return $err;
        }
        $q = $quotes->quote($type, (float) $data['pickup_latitude'], (float) $data['pickup_longitude'], $dLat, $dLng, $route);
        if ($e = $this->checkDistance($q['distance_km'])) {
            return $e;
        }

        return response()->json(['success' => true, 'data' => $q + ['destination' => ['lat' => $dLat, 'lng' => $dLng, 'name' => $route?->destination_name], 'vehicle_type_id' => $type->id]]);
    }

    /** Catalog of Egyptian destinations with straight-line distance from the pickup (approximate, use /intercity/estimate for the price). */
    public function destinations(Request $request): JsonResponse
    {
        $data = $request->validate(['lat' => 'nullable|numeric', 'lng' => 'nullable|numeric', 'q' => 'nullable|string|max:60']);
        $rows = collect(config('intercity_destinations'))->map(function ($c) use ($data) {
            $km = isset($data['lat'], $data['lng']) ? round(StraightLineRouting::haversineKm((float) $data['lat'], (float) $data['lng'], $c['lat'], $c['lng']) * 1.25, 0) : null;

            return $c + ['approx_road_km' => $km];
        });
        if (! empty($data['q'])) {
            $q = mb_strtolower($data['q']);
            $rows = $rows->filter(fn ($c) => str_contains(mb_strtolower($c['name'].' '.$c['name_ar'].' '.$c['governorate']), $q));
        }
        if (isset($data['lat'], $data['lng'])) {
            $rows = $rows->filter(fn ($c) => $c['approx_road_km'] >= config('intercity.min_km') * 0.8);
        }

        return response()->json(['success' => true, 'data' => $rows->sortBy('approx_road_km')->values()]);
    }

    public static function checkTrip(float $pLat, float $pLng, float $dLat, float $dLng): ?JsonResponse
    {
        [$a, $b, $c, $d] = config('intercity.bbox');
        if ($dLat < $a || $dLat > $b || $dLng < $c || $dLng > $d) {
            return response()->json(['success' => false, 'error_code' => 'DESTINATION_OUTSIDE_EGYPT', 'message' => 'Destination must be inside Egypt.'], 422);
        }
        if (! app(ServiceAreaService::class)->contains($pLat, $pLng)) {
            return response()->json(['success' => false, 'error_code' => 'OUTSIDE_SERVICE_AREA', 'message' => 'Pickup is outside our service area (Cairo and Giza).'], 422);
        }

        return null;
    }

    public static function checkDistance(float $km): ?JsonResponse
    {
        if ($km < (float) config('intercity.min_km')) {
            return response()->json(['success' => false, 'error_code' => 'TRIP_TOO_SHORT_FOR_INTERCITY', 'message' => 'This is a short trip. Book it as a city trip.'], 422);
        }
        if ($km > (float) config('intercity.max_km')) {
            return response()->json(['success' => false, 'error_code' => 'TRIP_TOO_LONG', 'message' => 'Destination is too far.'], 422);
        }

        return null;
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
