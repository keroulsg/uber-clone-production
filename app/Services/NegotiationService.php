<?php

namespace App\Services;

use App\Enums\RideStatus;
use App\Events\RideAccepted;
use App\Events\RideBidReceived;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\RideBid;
use App\Models\RideDriverOffer;
use App\Models\User;
use App\Support\Realtime;
use Illuminate\Support\Facades\DB;

/**
 * inDrive-style price negotiation. The rider proposes a fare, nearby drivers accept it or counter,
 * the rider picks one bid. The picked amount becomes the ride's agreed fare. All amounts are
 * checked against a band around the server quote, so a client cannot push a ride outside it.
 */
class NegotiationService
{
    public function __construct(private RideService $rides) {}

    /** @return array{min: float, max: float} */
    public function bounds(float $quotedFare): array
    {
        return [
            'min' => round($quotedFare * (float) config('negotiation.min_ratio', 0.6), 2),
            'max' => round($quotedFare * (float) config('negotiation.max_ratio', 2.5), 2),
        ];
    }

    public function amountAllowed(Ride $ride, float $amount): bool
    {
        $b = $this->bounds((float) $ride->estimated_fare);

        return $amount >= $b['min'] && $amount <= $b['max'];
    }

    /**
     * A driver bids on a negotiated ride. Amount equal to the rider's price is an "accept",
     * anything else a "counter". One live bid per driver; bidding again replaces the amount.
     */
    public function bid(int $rideId, Driver $driver, ?float $amount): RideBid
    {
        $bid = DB::transaction(function () use ($rideId, $driver, $amount) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->first();
            if (! $ride) {
                throw new \RuntimeException('Ride not found', 404);
            }
            if ($ride->fare_mode !== 'negotiated') {
                throw new \RuntimeException('This ride has a fixed price', 409);
            }
            if ($ride->status !== RideStatus::SearchingDriver) {
                throw new \RuntimeException('Ride is no longer available', 409);
            }

            $offer = RideDriverOffer::where('ride_id', $ride->id)->where('driver_id', $driver->id)
                ->whereIn('status', ['pending', 'bid'])->lockForUpdate()->first();
            if (! $offer) {
                throw new \RuntimeException('No pending offer for this ride', 403);
            }

            $amount = $amount ?? (float) $ride->offered_fare;
            $amount = round($amount, 2);
            if (! $this->amountAllowed($ride, $amount)) {
                $b = $this->bounds((float) $ride->estimated_fare);
                throw new \RuntimeException("Bid must be between {$b['min']} and {$b['max']} EGP", 422);
            }

            $kind = abs($amount - (float) $ride->offered_fare) < 0.005 ? 'accept' : 'counter';
            $bid = RideBid::updateOrCreate(
                ['ride_id' => $ride->id, 'driver_id' => $driver->id],
                ['amount' => $amount, 'kind' => $kind, 'status' => 'pending'],
            );
            $offer->update(['status' => 'bid']);

            Notification::create([
                'type' => 'ride_bid',
                'notifiable_type' => User::class,
                'notifiable_id' => $ride->rider_id,
                'data' => ['ride_id' => $ride->id, 'bid_id' => $bid->id, 'amount' => $amount, 'kind' => $kind, 'message' => "A driver offered {$amount} EGP."],
            ]);

            return $bid;
        });

        Realtime::emit(new RideBidReceived($bid));

        return $bid;
    }

    /** The rider picks a bid: the ride is assigned to that driver at that price. */
    public function select(int $rideId, int $bidId, int $riderUserId): Ride
    {
        $ride = DB::transaction(function () use ($rideId, $bidId, $riderUserId) {
            $ride = Ride::where('id', $rideId)->lockForUpdate()->first();
            if (! $ride || $ride->rider_id !== $riderUserId) {
                throw new \RuntimeException('Ride not found', 404);
            }
            if ($ride->fare_mode !== 'negotiated' || $ride->status !== RideStatus::SearchingDriver) {
                throw new \RuntimeException('Ride is not open for bids', 409);
            }

            $bid = RideBid::where('id', $bidId)->where('ride_id', $ride->id)->lockForUpdate()->first();
            if (! $bid || $bid->status !== 'pending') {
                throw new \RuntimeException('Bid is not available', 404);
            }

            $driver = Driver::find($bid->driver_id);
            $svc = app(DriverDebtService::class);
            $busy = Ride::where('driver_id', $bid->driver_id)->whereIn('status', [
                RideStatus::DriverAssigned, RideStatus::DriverArrived, RideStatus::RideStarted,
            ])->exists();
            if (! $driver || $busy || $svc->isLocked($driver->id)) {
                $bid->update(['status' => 'expired']);
                throw new \RuntimeException('This driver is no longer available. Pick another bid.', 409);
            }

            $bid->update(['status' => 'selected']);
            RideBid::where('ride_id', $ride->id)->where('id', '!=', $bid->id)->where('status', 'pending')->update(['status' => 'rejected']);

            // acceptRide marks the driver's offer accepted and every other offer rejected
            RideDriverOffer::where('ride_id', $ride->id)->where('driver_id', $driver->id)->update(['status' => 'pending']);
            $ride->agreed_fare = $bid->amount;
            $ride->save();

            return $this->rides->acceptRide($ride, $driver->id);
        });

        $ride->refresh();
        Notification::create([
            'type' => 'bid_selected',
            'notifiable_type' => User::class,
            'notifiable_id' => $ride->driver?->user_id,
            'data' => ['ride_id' => $ride->id, 'amount' => (float) $ride->agreed_fare, 'message' => 'The rider picked your offer.'],
        ]);
        Realtime::emit(new RideAccepted($ride));

        return $ride;
    }

    public function reject(int $rideId, int $bidId, int $riderUserId): void
    {
        $ride = Ride::where('id', $rideId)->where('rider_id', $riderUserId)->first();
        if (! $ride) {
            throw new \RuntimeException('Ride not found', 404);
        }
        $n = RideBid::where('id', $bidId)->where('ride_id', $ride->id)->where('status', 'pending')->update(['status' => 'rejected']);
        if (! $n) {
            throw new \RuntimeException('Bid is not available', 404);
        }
    }

    /** Close every open bid when the ride ends without a pick. */
    public function expireOpenBids(Ride $ride): void
    {
        RideBid::where('ride_id', $ride->id)->where('status', 'pending')->update(['status' => 'expired']);
    }
}
