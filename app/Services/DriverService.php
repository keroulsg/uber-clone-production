<?php

namespace App\Services;

use App\DTOs\UpdateDriverLocationDTO;
use App\Models\Driver;
use App\Repositories\DriverRepository;
use App\Repositories\VehicleRepository;
use App\Services\Location\DriverLocationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class DriverService
{
    public function __construct(
        private DriverRepository $driverRepo,
        private VehicleRepository $vehicleRepo,
    ) {}

    public function getProfile(int $userId): ?Driver
    {
        return $this->driverRepo->findByUserId($userId);
    }

    public function updateProfile(int $userId, array $data): bool
    {
        $driver = $this->driverRepo->findByUserId($userId);
        if (! $driver) {
            return false;
        }

        return $this->driverRepo->findById($driver->id)?->update($data);
    }

    public function updateLocation(UpdateDriverLocationDTO $dto): bool
    {
        $driver = Driver::find($dto->driverId);
        if (! $driver) {
            return false;
        }
        if (! $this->isPlausibleMove($driver->id, (float) $dto->latitude, (float) $dto->longitude)) {
            return false;
        }
        app(DriverLocationService::class)
            ->update($driver, (float) $dto->latitude, (float) $dto->longitude);

        // Standing still on an active ride: this resets the clock or lets it run for the safety check.
        app(RideStationaryService::class)->onFix($driver, (float) $dto->latitude, (float) $dto->longitude);

        return true;
    }

    public function toggleOnline(int $userId): ?bool
    {
        $driver = $this->driverRepo->findByUserId($userId);
        if (! $driver) {
            return null;
        }
        $driver->update(['is_online' => ! $driver->is_online]);
        if (! $driver->fresh()->is_online) {
            app(DriverLocationService::class)->forget($driver->id);
        }

        return $driver->fresh()->is_online;
    }

    /** Rejects teleports: an implied speed above the limit between two pings is treated as spoofed. */
    private function isPlausibleMove(int $driverId, float $lat, float $lng): bool
    {
        $key = "driver:{$driverId}:last-fix";
        $now = now()->timestamp;
        $last = Cache::get($key);
        Cache::put($key, ['lat' => $lat, 'lng' => $lng, 'ts' => $now], 3600);
        if (! $last) {
            return true;
        }
        $seconds = max(1, $now - $last['ts']);
        $km = $this->haversineKm($last['lat'], $last['lng'], $lat, $lng);
        $kmh = $km / ($seconds / 3600);
        if ($km > 0.5 && $kmh > (float) config('security.max_driver_speed_kmh', 250)) {
            Cache::put($key, $last, 3600); // keep the last believable fix
            Log::channel('security')->warning('gps_teleport_rejected', ['driver_id' => $driverId, 'km' => round($km, 2), 'kmh' => round($kmh)]);

            return false;
        }

        return true;
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }
}
