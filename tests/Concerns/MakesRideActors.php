<?php

namespace Tests\Concerns;

use App\Models\Driver;
use App\Models\Rider;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Models\Wallet;
use Laravel\Sanctum\Sanctum;

trait MakesRideActors
{
    protected User $riderUser;

    protected User $driverUser;

    protected Driver $driver;

    protected VehicleType $vehicleType;

    protected Vehicle $vehicle;

    protected function makeActors(): void
    {
        $this->riderUser = User::factory()->create();
        Rider::factory()->create(['user_id' => $this->riderUser->id]);
        $this->driverUser = User::factory()->create();
        $this->driver = Driver::factory()->create([
            'user_id' => $this->driverUser->id,
            'latitude' => 30.0600,
            'longitude' => 31.2400,
            'is_online' => true,
            'is_approved' => true,
            'is_verified' => true,
            'is_active' => true,
            'status' => 'approved',
        ]);
        $this->vehicleType = VehicleType::factory()->create([
            'slug' => 'economy',
            'base_fare' => 10,
            'per_km_rate' => 5,
            'per_minute_rate' => 0.5,
            'minimum_fare' => 20,
        ]);
        $this->vehicle = Vehicle::factory()->create([
            'driver_id' => $this->driver->id,
            'vehicle_type_id' => $this->vehicleType->id,
            'vehicle_class' => 'basic',
            'is_active' => true,
            'status' => 'active',
        ]);
        Wallet::create(['user_id' => $this->riderUser->id, 'balance' => 0, 'currency' => 'EGP']);
        Wallet::create(['user_id' => $this->driverUser->id, 'balance' => 0, 'currency' => 'EGP']);
    }

    protected function actAsRider(): static
    {
        Sanctum::actingAs($this->riderUser);

        return $this;
    }

    protected function actAsDriver(): static
    {
        Sanctum::actingAs($this->driverUser);

        return $this;
    }
}
