<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\IntercityRoute;
use App\Services\IntercityQuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminIntercityRouteController extends Controller
{
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'origin_area_id' => "$req|exists:service_areas,id",
            'destination_name' => "$req|string|max:255",
            'destination_governorate' => 'nullable|string|max:100',
            'destination_latitude' => "$req|numeric|between:-90,90",
            'destination_longitude' => "$req|numeric|between:-180,180",
            'vehicle_type_id' => "$req|exists:vehicle_types,id",
            'distance_km' => 'nullable|numeric|min:1',
            'price' => "$req|numeric|min:1",
            'is_active' => 'sometimes|boolean',
        ];
    }

    public function index(IntercityQuoteService $quotes): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => IntercityRoute::with('originArea', 'vehicleType')->orderBy('destination_name')->get(),
            'meta' => [
                'pricing_mode' => $quotes->pricingMode(),
                'note' => 'With pricing_mode formula (the default) the price stored on a route is a reference only: riders pay the distance and time fare.',
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $route = IntercityRoute::create($request->validate($this->rules(true)));

        return response()->json(['success' => true, 'data' => $route], 201);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        $route = IntercityRoute::findOrFail($id);
        $route->update($request->validate($this->rules(false)));

        return response()->json(['success' => true, 'data' => $route->fresh()]);
    }

    public function destroy(int $id): JsonResponse
    {
        IntercityRoute::findOrFail($id)->delete();

        return response()->json(['success' => true, 'message' => 'Route deleted']);
    }
}
