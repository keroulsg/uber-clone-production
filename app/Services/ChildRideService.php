<?php

namespace App\Services;

use App\Enums\RideStatus;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\Setting;
use App\Models\TripShare;
use App\Models\User;

/**
 * A child travelling alone. The mother books from her own account, so she is the rider and the
 * guardian: she holds the handover codes, the live link is created for her, and any stop the
 * captain wants has to come to her first.
 */
class ChildRideService
{
    public function __construct(private TripShareService $shares) {}

    /**
     * Child rides are their own switch: off by default, separate from women's mode, and flipped
     * from the admin panel. While it is off the booking is refused, so the apps hide the option.
     */
    public function enabled(): bool
    {
        $setting = Setting::cached('child_rides_enabled');
        if ($setting !== null && $setting !== '') {
            return in_array((string) $setting, ['1', 'true', 'on'], true);
        }

        return (bool) config('women_mode.child_rides_enabled', false);
    }

    /** Called once the ride row exists: codes, automatic live link, and the guardian's notification. */
    public function prepare(Ride $ride): Ride
    {
        if (! $ride->unaccompanied_child) {
            return $ride;
        }

        $length = (int) config('women_mode.handover_code_length', 4);

        $ride->update([
            'pickup_code' => $this->code($length),
            'dropoff_code' => $this->code($length),
            'stop_request_state' => null,
        ]);

        $share = $this->shares->create($ride, (int) $ride->rider_id);

        $this->notify((int) $ride->rider_id, 'child_ride_booked', [
            'ride_id' => $ride->id,
            'pickup_code' => $ride->pickup_code,
            'dropoff_code' => $ride->dropoff_code,
            'trip_share_url' => $this->shares->url($share),
            'message' => "Your child's ride is booked. Give the pickup code to the captain, and share the drop-off code with whoever meets your child.",
        ]);

        return $ride->fresh();
    }

    /** The captain types the code the guardian gives him at pickup. */
    public function verifyPickup(Ride $ride, string $code): Ride
    {
        $this->assertChildRide($ride);

        if ($ride->pickup_code === null) {
            throw new \RuntimeException('This ride has no handover code', 422);
        }

        if ($ride->pickup_code_verified_at !== null) {
            return $ride;
        }

        if (! hash_equals((string) $ride->pickup_code, trim($code))) {
            throw new \RuntimeException('That pickup code is not right', 422);
        }

        $ride->update(['pickup_code_verified_at' => now()]);

        $this->notify((int) $ride->rider_id, 'child_ride_pickup_confirmed', [
            'ride_id' => $ride->id,
            'message' => 'The captain entered the pickup code. Your child is with him in the car.',
        ]);

        return $ride->fresh();
    }

    /** The adult meeting the child gives the captain the drop-off code. */
    public function verifyDropoff(Ride $ride, string $code): Ride
    {
        $this->assertChildRide($ride);

        if ($ride->dropoff_code === null) {
            throw new \RuntimeException('This ride has no handover code', 422);
        }

        if ($ride->dropoff_code_verified_at !== null) {
            return $ride;
        }

        if (! hash_equals((string) $ride->dropoff_code, trim($code))) {
            throw new \RuntimeException('That drop-off code is not right', 422);
        }

        $ride->update(['dropoff_code_verified_at' => now()]);

        $this->notify((int) $ride->rider_id, 'child_ride_dropoff_confirmed', [
            'ride_id' => $ride->id,
            'message' => 'The captain entered the drop-off code. Your child has been handed over.',
        ]);

        return $ride->fresh();
    }

    /** The captain may not add a stop on his own: he asks, she answers. */
    public function requestStop(Ride $ride, string $reason): Ride
    {
        $this->assertChildRide($ride);

        if ($ride->status !== RideStatus::RideStarted) {
            throw new \RuntimeException('A stop can only be asked for during the trip', 422);
        }

        $ride->update([
            'stop_request_state' => 'pending',
            'stop_request_reason' => $reason,
            'stop_requested_at' => now(),
            'stop_decided_at' => null,
        ]);

        $this->notify((int) $ride->rider_id, 'child_ride_stop_requested', [
            'ride_id' => $ride->id,
            'reason' => $reason,
            'message' => "The captain asks to stop on the way: {$reason}",
        ]);

        return $ride->fresh();
    }

    public function decideStop(Ride $ride, bool $approved): Ride
    {
        $this->assertChildRide($ride);

        if ($ride->stop_request_state !== 'pending') {
            throw new \RuntimeException('There is no stop waiting for an answer', 422);
        }

        $ride->update([
            'stop_request_state' => $approved ? 'approved' : 'declined',
            'stop_decided_at' => now(),
        ]);

        if ($ride->driver_id) {
            $driver = $ride->driver;
            if ($driver && $driver->user_id) {
                $this->notify((int) $driver->user_id, $approved ? 'child_ride_stop_approved' : 'child_ride_stop_declined', [
                    'ride_id' => $ride->id,
                    'message' => $approved
                        ? 'The guardian allowed the stop.'
                        : 'The guardian did not allow the stop. Continue to the destination.',
                ]);
            }
        }

        return $ride->fresh();
    }

    /** What the guardian's app needs on a child ride. */
    public function guardianPayload(Ride $ride): array
    {
        $share = $ride->rider_id
            ? TripShare::where('ride_id', $ride->id)
                ->where('user_id', $ride->rider_id)
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->first()
            : null;

        $driver = $ride->relationLoaded('driver') ? $ride->driver : $ride->driver;

        return [
            'unaccompanied' => true,
            'passengerName' => $ride->child_passenger_name,
            'passengerAge' => $ride->child_passenger_age,
            'pickupCode' => $ride->pickup_code,
            'dropoffCode' => $ride->dropoff_code,
            'handover' => [
                'pickupRequired' => true,
                'pickupConfirmed' => $ride->pickup_code_verified_at !== null,
                'dropoffRequired' => true,
                'dropoffConfirmed' => $ride->dropoff_code_verified_at !== null,
            ],
            'tripShareUrl' => $share ? $this->shares->url($share) : null,
            'captainPhone' => $driver?->user?->phone,
            'sosAvailable' => true,
            'stop' => [
                'state' => $ride->stop_request_state,
                'reason' => $ride->stop_request_reason,
                'requestedAt' => $ride->stop_requested_at?->toIso8601String(),
                'decidedAt' => $ride->stop_decided_at?->toIso8601String(),
            ],
        ];
    }

    private function assertChildRide(Ride $ride): void
    {
        if (! $ride->unaccompanied_child) {
            throw new \RuntimeException('This ride is not a child ride', 422);
        }
    }

    private function code(int $length): string
    {
        $length = max(4, min(8, $length));
        $max = (10 ** $length) - 1;

        return str_pad((string) random_int(0, $max), $length, '0', STR_PAD_LEFT);
    }

    private function notify(int $userId, string $type, array $data): void
    {
        Notification::create([
            'type' => $type,
            'notifiable_type' => User::class,
            'notifiable_id' => $userId,
            'data' => $data,
        ]);
    }
}
