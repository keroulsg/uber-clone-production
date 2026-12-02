<?php

namespace App\Services;

use App\DTOs\UpdateDriverLocationDTO;
use App\Models\Driver;
use App\Repositories\DriverRepository;
use App\Repositories\VehicleRepository;
use App\Services\Location\DriverLocationService;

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
        app(DriverLocationService::class)
            ->update($driver, (float) $dto->latitude, (float) $dto->longitude);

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
}
