<?php

namespace App\Repositories;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\Ride;
use App\Models\RideDriverOffer;
use App\Services\DriverDebtService;
use App\Services\Hex\HexGrid;
use App\Services\Location\DriverLocationService;
use Illuminate\Database\Eloquent\Collection;

class DriverRepository
{
    public function findById(int $id): ?Driver
    {
        return Driver::with('user', 'vehicles.vehicleType')->find($id);
    }

    public function findByUserId(int $userId): ?Driver
    {
        return Driver::where('user_id', $userId)->first();
    }

    public function create(array $data): Driver
    {
        return Driver::create($data);
    }

    public function findOnline(): Collection
    {
        return Driver::online()->get();
    }

    public function findNearby(float $lat, float $lng, float $radiusKm): Collection
    {
        $latDelta = $radiusKm / 111.32;
        $lngDelta = $radiusKm / (111.32 * cos(deg2rad($lat)));

        return Driver::online()
            ->whereBetween('latitude', [$lat - $latDelta, $lat + $latDelta])
            ->whereBetween('longitude', [$lng - $lngDelta, $lng + $lngDelta])
            ->get();
    }

    public function findEligibleForRide(float $pickupLat, float $pickupLng, int $vehicleTypeId, ?int $excludeRideId = null, bool $intercity = false, bool $femaleOnly = false, bool $childSeatRequired = false): Collection
    {
        $radiusKm = (float) config('dispatch.search_radius_km', 50);
        $locations = app(DriverLocationService::class);

        $query = Driver::online()
            ->where('is_approved', true)
            ->where('status', 'approved')
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->whereHas('vehicles', fn ($q) => $q->where('vehicle_type_id', $vehicleTypeId)->where('is_active', true)->where('status', 'active'));

        if ($intercity) {
            $query->where('accepts_intercity', true);
        }

        // Women's mode: only captains an admin approved as female, never a self-declared flag
        if ($femaleOnly) {
            $query->where('female_only', true)->whereNotNull('women_mode_approved_at');
        }

        if ($childSeatRequired) {
            $query->where('has_child_seat', true);
        }

        $distances = null;
        if ($locations->usesRedis()) {
            // Redis geo index: candidates come back nearest first, no row scan
            $distances = $locations->nearbyIds($pickupLat, $pickupLng, $radiusKm);
            $query->whereIn('id', array_keys($distances) ?: [0]);
        } else {
            $latDelta = $radiusKm / 111.32;
            $lngDelta = $radiusKm / (111.32 * cos(deg2rad($pickupLat)));
            $query->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->whereBetween('latitude', [$pickupLat - $latDelta, $pickupLat + $latDelta])
                ->whereBetween('longitude', [$pickupLng - $lngDelta, $pickupLng + $lngDelta]);
        }

        $drivers = $query->get()->reject(fn (Driver $d) => $d->debt_locked_at !== null);

        // Two set queries for the whole candidate list instead of one per driver
        $ids = $drivers->pluck('id')->all();
        $busy = $ids ? Ride::whereIn('status', [
            RideStatus::DriverAssigned,
            RideStatus::DriverArrived,
            RideStatus::RideStarted,
        ])->whereIn('driver_id', $ids)->pluck('driver_id')->all() : [];
        $locked = app(DriverDebtService::class)->lockedAmong($ids);
        $drivers = $drivers->reject(fn (Driver $d) => in_array($d->id, $busy) || in_array($d->id, $locked));

        if ($excludeRideId) {
            $excludedDriverIds = RideDriverOffer::where('ride_id', $excludeRideId)
                ->whereIn('status', ['rejected', 'expired', 'bid'])
                ->pluck('driver_id')
                ->toArray();
            $drivers = $drivers->reject(fn (Driver $d) => in_array($d->id, $excludedDriverIds));
        }

        $km = fn (Driver $d) => $distances[$d->id] ?? $this->haversine($pickupLat, $pickupLng, $d->latitude, $d->longitude);
        if (! config('hex.dispatch_enabled', true)) {
            return $drivers->sortBy($km)->values();
        }

        // Hex dispatch: captains in the pickup hex first, then ring by ring, nearest first inside a ring.
        // Anyone farther than the ring limit still follows, so the old radius search stays the fallback.
        $grid = app(HexGrid::class);
        $origin = $grid->cell($pickupLat, $pickupLng);
        $maxRing = (int) config('hex.dispatch_rings', 3) + 1;

        return $drivers->sortBy(fn (Driver $d) => [
            min($grid->distance($origin, $grid->cell((float) $d->latitude, (float) $d->longitude)), $maxRing),
            // Within the same 300 m band a higher loyalty tier is offered the trip first
            (int) floor($km($d) / 0.3),
            -((int) $d->loyalty_tier),
            $km($d),
        ])->values();
    }

    private function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }
}
