<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HexSurgeOverride;
use App\Services\FareQuoteService;
use App\Services\Hex\HexGrid;
use App\Services\Hex\HexSurgeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HexController extends Controller
{
    public function __construct(private HexGrid $grid, private HexSurgeService $surge) {}

    /** Captain overlay: hexes with surge near a point. all=1 returns every active hex. */
    public function overlay(Request $request): JsonResponse
    {
        $d = $request->validate([
            'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180',
            'rings' => 'nullable|integer|between:1,15', 'all' => 'nullable|boolean',
        ]);

        return response()->json(['success' => true, 'data' => $this->surge->overlay(
            (float) $d['latitude'], (float) $d['longitude'], (int) ($d['rings'] ?? 6), (bool) ($d['all'] ?? false)
        )]);
    }

    /** Rider indicator: the multiplier at the pickup point. */
    public function at(Request $request): JsonResponse
    {
        $d = $request->validate(['latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180']);
        $lat = (float) $d['latitude'];
        $lng = (float) $d['longitude'];
        $m = app(FareQuoteService::class)->surgeAt($lat, $lng);

        return response()->json(['success' => true, 'data' => [
            'cell' => $this->grid->cell($lat, $lng), 'multiplier' => $m, 'is_surge' => $m > 1.0,
        ]]);
    }

    /** Admin: all hexes with demand, supply, multiplier and any manual override. */
    public function adminZones(): JsonResponse
    {
        $rows = [];
        foreach ($this->surge->multipliers() as $cell => $info) {
            [$lat, $lng] = $this->grid->center($cell);
            $rows[] = array_merge(['cell' => $cell, 'center' => ['lat' => round($lat, 5), 'lng' => round($lng, 5)], 'boundary' => $this->grid->boundary($cell)], $info);
        }

        return response()->json(['success' => true, 'data' => $rows, 'settings' => [
            'edge_km' => config('hex.edge_km'), 'surge_enabled' => (bool) config('hex.surge_enabled'),
            'max_surge' => (float) config('pricing.max_surge', 3.0), 'steps' => config('hex.steps'), 'min_demand' => config('hex.min_demand'),
        ]]);
    }

    /** Admin: force a multiplier on a hex (by cell id or by lat/lng) for N minutes. */
    public function adminOverride(Request $request): JsonResponse
    {
        $d = $request->validate([
            'cell' => 'nullable|string|max:32', 'latitude' => 'nullable|numeric|between:-90,90', 'longitude' => 'nullable|numeric|between:-180,180',
            'multiplier' => 'required|numeric|min:1|max:'.(float) config('pricing.max_surge', 3.0), 'minutes' => 'nullable|integer|min:5|max:1440',
        ]);
        $cell = $d['cell'] ?? (isset($d['latitude'], $d['longitude']) ? $this->grid->cell((float) $d['latitude'], (float) $d['longitude']) : null);
        if (! $cell || ! $this->grid->isValid($cell)) {
            return response()->json(['success' => false, 'message' => 'Give a valid cell or latitude and longitude'], 422);
        }
        $o = HexSurgeOverride::updateOrCreate(['cell' => $cell], [
            'multiplier' => $d['multiplier'], 'is_active' => true, 'expires_at' => now()->addMinutes((int) ($d['minutes'] ?? 60)),
        ]);

        return response()->json(['success' => true, 'data' => ['cell' => $o->cell, 'multiplier' => (float) $o->multiplier, 'expires_at' => $o->expires_at]], 201);
    }

    public function adminClear(string $cell): JsonResponse
    {
        HexSurgeOverride::where('cell', $cell)->update(['is_active' => false]);

        return response()->json(['success' => true]);
    }
}
