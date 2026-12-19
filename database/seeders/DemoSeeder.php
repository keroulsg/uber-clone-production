<?php

namespace Database\Seeders;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Models\IntercityRoute;
use App\Models\Ride;
use App\Models\Rider;
use App\Models\ServiceArea;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Models\Wallet;
use App\Services\RideService;
use App\Services\Routing\StraightLineRouting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * Local test data: an admin, a rider, drivers near Zamalek (Cairo) and Dokki (Giza), plus a few intercity routes.
 * Run on purpose with `php artisan db:seed --class=DemoSeeder`. Refuses to run outside APP_ENV=local,
 * unless ALLOW_DEMO_SEED=true (a throwaway trial instance, see config/demo.php).
 * Every account uses the password "password123".
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local') && ! config('demo.allow_seed')) {
            throw new \RuntimeException('DemoSeeder only runs when APP_ENV=local, or when ALLOW_DEMO_SEED=true on a throwaway instance.');
        }

        $this->call([
            CoreDataSeeder::class,
            ServiceAreaSeeder::class,
            FeatureFlagSeeder::class,
            CancellationReasonSeeder::class,
        ]);

        $admin = $this->user('admin@test.com', 'Demo Admin', '01000000001');
        $this->giveRole($admin, 'admin');

        $rider = $this->user('rider@test.com', 'Demo Rider', '01000000002');
        Rider::firstOrCreate(['user_id' => $rider->id], ['is_active' => true]);
        $this->giveRole($rider, 'rider');

        $economy = VehicleType::where('slug', 'economy')->first();
        $comfort = VehicleType::where('slug', 'comfort')->first();

        // [email, name, phone, lat, lng, vehicle type, plate, make/model]
        $seededDrivers = [];
        $drivers = [
            ['driver@test.com', 'Demo Driver (Zamalek)', '01000000003', 30.0600, 31.2400, $economy, 'DEMO 1001', 'Hyundai Accent'],
            ['driver2@test.com', 'Demo Driver 2 (Dokki)', '01000000004', 30.0380, 31.2120, $economy, 'DEMO 1002', 'Kia Cerato'],
            ['driver3@test.com', 'Demo Driver 3 (Giza)', '01000000005', 30.0131, 31.2089, $comfort, 'DEMO 1003', 'Toyota Corolla'],
        ];
        foreach ($drivers as [$email, $name, $phone, $lat, $lng, $type, $plate, $model]) {
            $u = $this->user($email, $name, $phone);
            $this->giveRole($u, 'driver');
            $d = Driver::firstOrCreate(['user_id' => $u->id], [
                'license_number' => 'LIC-'.$phone,
                'is_online' => true, 'is_approved' => true, 'is_verified' => true, 'is_active' => true, 'status' => 'approved',
            ]);
            $d->forceFill(['latitude' => $lat, 'longitude' => $lng, 'is_online' => true, 'accepts_intercity' => true])->save();
            $vehicle = Vehicle::where('driver_id', $d->id)->first();
            if (! $vehicle) {
                $vehicle = Vehicle::factory()->create([
                    'driver_id' => $d->id, 'vehicle_type_id' => $type->id, 'vehicle_class' => 'basic',
                    'license_plate' => $plate, 'is_active' => true, 'status' => 'active',
                ]);
            }
            $seededDrivers[] = ['driver' => $d, 'vehicle' => $vehicle];
        }

        $cairo = ServiceArea::where('slug', 'cairo')->first();
        if ($cairo && $economy) {
            // Known road distances; every other catalog city uses straight line x 1.25 (the quote always re-routes live)
            $known = ['alexandria' => 220, 'ain-sokhna' => 120, 'hurghada' => 460];
            foreach (config('intercity_destinations') as $c) {
                $km = $known[$c['key']] ?? (int) round(StraightLineRouting::haversineKm((float) $cairo->center_latitude, (float) $cairo->center_longitude, $c['lat'], $c['lng']) * 1.25);
                if ($km < (int) config('intercity.min_km')) {
                    continue;
                }
                IntercityRoute::updateOrCreate(
                    ['origin_area_id' => $cairo->id, 'destination_name' => $c['name'], 'vehicle_type_id' => $economy->id],
                    ['destination_governorate' => $c['governorate'], 'destination_latitude' => $c['lat'], 'destination_longitude' => $c['lng'], 'distance_km' => $km, 'price' => round(15 + $km * 8, 0), 'is_active' => true]
                );
            }
        }

        $this->completedRides($rider, $seededDrivers, $economy);
    }

    /**
     * Two finished cash rides, so the captain app opens with earnings, the rider app with trip history
     * and the admin dashboard with numbers. They go through the real completion path, so the fare, the
     * commission and the double-entry journal are the ones a live ride would have written.
     *
     * @param  array<int, array{driver: Driver, vehicle: Vehicle}>  $drivers
     */
    private function completedRides(User $rider, array $drivers, ?VehicleType $type): void
    {
        if (! $type || $drivers === [] || Ride::where('rider_id', $rider->id)->exists()) {
            return;
        }

        $service = app(RideService::class);

        // [pickup name, lat, lng, destination name, lat, lng, km, minutes]
        $trips = [
            ['Zamalek, Cairo', 30.0600, 31.2400, 'Dokki, Giza', 30.0380, 31.2120, 7.4, 21],
            ['Giza square', 30.0131, 31.2089, 'Zamalek, Cairo', 30.0600, 31.2400, 9.1, 26],
        ];

        foreach ($trips as $i => $trip) {
            $entry = $drivers[$i % count($drivers)];
            $ride = Ride::create([
                'rider_id' => $rider->id,
                'driver_id' => $entry['driver']->id,
                'vehicle_id' => $entry['vehicle']->id,
                'vehicle_type_id' => $type->id,
                'pickup_latitude' => $trip[1], 'pickup_longitude' => $trip[2], 'pickup_address' => $trip[0],
                'destination_latitude' => $trip[4], 'destination_longitude' => $trip[5], 'destination_address' => $trip[3],
                'status' => RideStatus::RideStarted,
                'estimated_distance' => $trip[6], 'estimated_duration' => $trip[7],
                'payment_method' => 'cash',
                'started_at' => now()->subMinutes($trip[7] + 5),
            ]);

            $service->completeRide($ride->id, (float) $trip[6], (int) $trip[7]);
        }
    }

    private function giveRole(User $u, string $name): void
    {
        $role = Role::findOrCreate($name, 'web');
        if (! $u->roles()->where('roles.id', $role->id)->exists()) {
            $u->roles()->attach($role->id);
        }
    }

    private function user(string $email, string $name, string $phone): User
    {
        $u = User::firstOrNew(['email' => $email]);
        $u->forceFill(['name' => $name, 'phone' => $phone, 'password' => Hash::make('password123'), 'is_active' => true,
            'email_verified_at' => now(), 'phone_verified_at' => now()])->save();
        Wallet::firstOrCreate(['user_id' => $u->id], ['balance' => 0, 'currency' => 'EGP', 'is_active' => true]);

        return $u;
    }
}
