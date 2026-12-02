<?php

// Seeds a load-test database and writes tokens to loadtest/tokens.json. Run: php loadtest/seed.php
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Models\Driver;
use App\Models\Rider;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Database\Seeders\ServiceAreaSeeder;
use Illuminate\Contracts\Console\Kernel;

$riders = (int) ($argv[1] ?? 200);
$drivers = (int) ($argv[2] ?? 200);

(new ServiceAreaSeeder)->run();
$type = VehicleType::factory()->create(['slug' => 'economy', 'base_fare' => 10, 'per_km_rate' => 5, 'per_minute_rate' => 0.5, 'minimum_fare' => 20]);

$out = ['vehicle_type_id' => $type->id, 'riders' => [], 'drivers' => []];
for ($i = 0; $i < $drivers; $i++) {
    $u = User::factory()->create(['is_active' => true]);
    $d = Driver::factory()->create([
        'user_id' => $u->id, 'is_online' => true, 'is_approved' => true, 'is_verified' => true,
        'is_active' => true, 'status' => 'approved',
        'latitude' => 30.00 + mt_rand(0, 1000) / 10000, 'longitude' => 31.20 + mt_rand(0, 1000) / 10000,
    ]);
    Vehicle::factory()->create(['driver_id' => $d->id, 'vehicle_type_id' => $type->id, 'is_active' => true, 'status' => 'active']);
    $out['drivers'][] = ['token' => $u->createToken('load')->plainTextToken, 'id' => $d->id];
}
for ($i = 0; $i < $riders; $i++) {
    $u = User::factory()->create(['is_active' => true]);
    Rider::factory()->create(['user_id' => $u->id]);
    $out['riders'][] = ['token' => $u->createToken('load')->plainTextToken];
}
file_put_contents(__DIR__.'/tokens.json', json_encode($out));
echo "seeded $riders riders, $drivers drivers\n";
