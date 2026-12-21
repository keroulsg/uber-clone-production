<?php

namespace App\Services;

use App\Enums\RideStatus;
use App\Events\DriverArrived;
use App\Events\RideCompleted;
use App\Events\RideOfferedToDriver;
use App\Events\RideStarted;
use App\Jobs\DispatchRide;
use App\Jobs\ExpireRideOffer;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\RideDriverOffer;
use App\Models\RideStatusHistory;
use App\Models\User;
use App\Models\Vehicle;
use App\Repositories\DriverRepository;
use App\Repositories\RideRepository;
use App\Services\Loyalty\LoyaltyService;
use App\Support\Realtime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RideService
{
    public function __construct(
        private RideRepository $rideRepo,
        private FareCalculationService $fareCalc,
        private PaymentService $paymentService,
        private DriverRepository $driverRepo,
    ) {}

    public function createRide(array $data): Ride
    {
        $ride = $this->rideRepo->create($data);

        RideStatusHistory::create([
            'ride_id' => $ride->id,
            'status' => RideStatus::SearchingDriver->value,
            'created_at' => now(),
        ]);

        // A child travelling alone: handover codes and the guardian's live link exist before anyone is offered the ride
        $ride = app(ChildRideService::class)->prepare($ride);

        $this->dispatchRide($ride);

        return $ride->fresh();
    }

    /**
     * The single dispatch path. Offers the ride to the nearest eligible driver who has not
     * already rejected or let an offer expire. A queued job expires the offer after the TTL
     * and calls this again. When nobody is eligible it retries until the search window ends,
     * then cancels the ride.
     */
    public function dispatchRide(Ride $ride): ?RideDriverOffer
    {
        // One dispatcher per ride at a time, so two workers can never create two live offers
        $lock = Cache::lock("dispatch:ride:{$ride->id}", 15);
        if (! $lock->get()) {
            return null;
        }

        try {
            return $this->dispatchRideLocked($ride);
        } finally {
            $lock->release();
        }
    }

    private function dispatchRideLocked(Ride $ride): ?RideDriverOffer
    {
        $ride = Ride::find($ride->id);
        if (! $ride || $ride->status !== RideStatus::SearchingDriver) {
            return null;
        }

        if (RideDriverOffer::where('ride_id', $ride->id)->where('status', 'pending')->exists()) {
            return null; // someone is already deciding
        }

        $negotiated = $ride->fare_mode === 'negotiated';
        $window = (int) config('dispatch.search_window_seconds', 300);
        $maxOffers = (int) config('dispatch.max_offers_per_ride', 10);
        $offered = RideDriverOffer::where('ride_id', $ride->id)->count();
        // A negotiated ride is shown to a batch of drivers at once, so only the time window ends the search
        $searchExpired = ($ride->dispatch_started_at ?? $ride->created_at)->diffInSeconds(now()) >= $window || (! $negotiated && $offered >= $maxOffers);

        // Women's mode: until she says yes to a male captain, only female captains are offered this ride.
        // A child travelling alone: only female captains, and there is no yes that changes that.
        $femaleOnly = (bool) $ride->unaccompanied_child || ((bool) $ride->women_mode && ! $ride->male_captain_consent);
        $childSeatRequired = (bool) $ride->child_seat_required;

        if ($femaleOnly) {
            // A rider who asked for a female captain waits for one: the offer cap and the search window do not end it.
            $searchExpired = false;
        }

        // She was asked and never answered: stop holding the ride open forever.
        if ($femaleOnly && $ride->consent_requested_at
            && $ride->consent_requested_at->diffInSeconds(now()) >= (int) config('women_mode.max_wait_seconds', 900)) {
            $this->cancelUnmatched($ride);

            return null;
        }

        // A child ride waits for a female captain, but not forever: stop and let the guardian know.
        if ($ride->unaccompanied_child && $ride->consent_requested_at === null
            && ($ride->dispatch_started_at ?? $ride->created_at)->diffInSeconds(now()) >= (int) config('women_mode.max_wait_seconds', 900)) {
            $this->cancelUnmatched($ride);

            return null;
        }

        $eligible = $searchExpired ? collect() : $this->driverRepo->findEligibleForRide(
            (float) $ride->pickup_latitude,
            (float) $ride->pickup_longitude,
            (int) $ride->vehicle_type_id,
            $ride->id,
            ($ride->trip_type ?? 'local') === 'intercity',
            $femaleOnly,
            $childSeatRequired,
        );

        if ($eligible->isEmpty()) {
            if ($femaleOnly) {
                // Never fall back to a male captain on our own. Ask her, and keep looking for a female one.
                $this->requestGenderConsent($ride);
            }

            if ($searchExpired && ! $femaleOnly) {
                $this->cancelUnmatched($ride);
            } else {
                Log::info('No eligible drivers for ride, will retry', ['ride_id' => $ride->id]);
                // A sync queue runs delayed jobs at once, which would loop forever: only retry on real queues
                if (config('queue.default') !== 'sync') {
                    DispatchRide::dispatch($ride->id)->delay(now()->addSeconds((int) config('dispatch.retry_interval_seconds', 15)));
                }
            }

            return null;
        }

        if ($negotiated) {
            return $this->offerToBatch($ride, $eligible->take((int) config('negotiation.batch_size', 8)));
        }

        $driver = $eligible->first();
        $offer = RideDriverOffer::create([
            'ride_id' => $ride->id,
            'driver_id' => $driver->id,
            'status' => 'pending',
        ]);

        if ($driver->user_id) {
            Notification::create([
                'type' => 'new_ride_request',
                'notifiable_type' => User::class,
                'notifiable_id' => $driver->user_id,
                'data' => [
                    'ride_id' => $ride->id,
                    'pickup_address' => $ride->pickup_address,
                    'message' => 'New ride request near '.$ride->pickup_address,
                ],
            ]);
        }

        ExpireRideOffer::dispatch($offer->id)->delay(now()->addSeconds((int) config('dispatch.offer_ttl_seconds', 60)));
        Realtime::emit(new RideOfferedToDriver($driver->id, $ride, $this->offerTtl($ride)));

        Log::info('Offer sent to driver', ['ride_id' => $ride->id, 'driver_id' => $driver->id]);

        return $offer;
    }

    /** Negotiated mode: every driver in the batch sees the request and may bid until the window closes. */
    private function offerToBatch(Ride $ride, $drivers): RideDriverOffer
    {
        $first = null;
        foreach ($drivers as $driver) {
            $offer = RideDriverOffer::create(['ride_id' => $ride->id, 'driver_id' => $driver->id, 'status' => 'pending']);
            $first ??= $offer;

            if ($driver->user_id) {
                Notification::create([
                    'type' => 'new_ride_request',
                    'notifiable_type' => User::class,
                    'notifiable_id' => $driver->user_id,
                    'data' => [
                        'ride_id' => $ride->id,
                        'pickup_address' => $ride->pickup_address,
                        'offered_fare' => (float) $ride->offered_fare,
                        'message' => 'New request near '.$ride->pickup_address.': rider offers '.$ride->offered_fare.' EGP',
                    ],
                ]);
            }

            ExpireRideOffer::dispatch($offer->id)->delay(now()->addSeconds($this->offerTtl($ride)));
            Realtime::emit(new RideOfferedToDriver($driver->id, $ride, $this->offerTtl($ride)));
        }

        return $first;
    }

    /**
     * Women's mode with no female captain free: ask the rider before a male captain is offered.
     * Asked once, and never before the grace period so a female captain gets a fair chance.
     */
    private function requestGenderConsent(Ride $ride): void
    {
        // A child travelling alone is never offered to a male captain, so the guardian is never asked.
        if ($ride->unaccompanied_child) {
            return;
        }

        if ($ride->male_captain_consent || $ride->consent_requested_at !== null) {
            return;
        }

        $grace = (int) config('women_mode.consent_after_seconds', 45);
        if ($ride->created_at && $ride->created_at->diffInSeconds(now()) < $grace) {
            return;
        }

        $ride->update([
            'gender_match_state' => 'awaiting_consent',
            'consent_requested_at' => now(),
        ]);

        Notification::create([
            'type' => 'gender_consent_needed',
            'notifiable_type' => User::class,
            'notifiable_id' => $ride->rider_id,
            'data' => [
                'ride_id' => $ride->id,
                'message' => 'No female captain is free right now. You can allow a male captain, keep waiting, or cancel.',
            ],
        ]);
    }

    public function offerTtl(Ride $ride): int
    {
        return $ride->fare_mode === 'negotiated'
            ? (int) config('negotiation.bid_window_seconds', 90)
            : (int) config('dispatch.offer_ttl_seconds', 60);
    }

    private function cancelUnmatched(Ride $ride): void
    {
        app(NegotiationService::class)->expireOpenBids($ride);
        try {
            $this->cancelRide($ride->id, 'No drivers available', 'system');
        } catch (\RuntimeException $e) {
            // already moved on
        }
    }

    /** Expire stale offers for this ride, then offer to the next driver. */
    public function processDriverOffers(Ride $ride): void
    {
        if ($ride->status !== RideStatus::SearchingDriver) {
            return;
        }

        RideDriverOffer::where('ride_id', $ride->id)->where('status', 'pending')
            ->where('created_at', '<=', now()->subSeconds($this->offerTtl($ride)))
            ->update(['status' => 'expired']);

        $this->dispatchRide($ride);
    }

    /** A driver takes the ride. Caller holds the ride lock when it needs one. */
    public function acceptRide(Ride $ride, int $driverId): Ride
    {
        return DB::transaction(function () use ($ride, $driverId) {
            // Serialise on the driver row: a captain can never be assigned two live rides by racing accepts
            Driver::where('id', $driverId)->lockForUpdate()->first();
            $busy = Ride::where('driver_id', $driverId)->where('id', '!=', $ride->id)
                ->whereIn('status', [RideStatus::DriverAssigned, RideStatus::DriverArrived, RideStatus::RideStarted])
                ->exists();
            if ($busy) {
                throw new \RuntimeException('You already have an active ride', 409);
            }

            return $this->assignDriver($ride, $driverId);
        });
    }

    private function assignDriver(Ride $ride, int $driverId): Ride
    {
        $driver = Driver::find($driverId);
        if (! $driver) {
            throw new \RuntimeException('Driver not found', 404);
        }

        // Defence in depth: a child travelling alone is never given to a male captain, whatever the ride row says.
        if ($ride->unaccompanied_child && ! $driver->servesWomenMode()) {
            throw new \RuntimeException('A child ride goes to a female captain only', 403);
        }

        // Defence in depth: an offer is never sent to a male captain in women's mode, and if one
        // arrives by another path he still cannot take the ride without her consent.
        if ($ride->women_mode && ! $ride->male_captain_consent && ! $driver->servesWomenMode()) {
            throw new \RuntimeException('This ride is for a female captain', 403);
        }

        if ($ride->child_seat_required && ! $driver->has_child_seat) {
            throw new \RuntimeException('This ride needs a captain with a child seat', 403);
        }

        RideDriverOffer::where('ride_id', $ride->id)->where('driver_id', $driverId)->update(['status' => 'accepted']);
        RideDriverOffer::where('ride_id', $ride->id)->where('driver_id', '!=', $driverId)->update(['status' => 'rejected']);

        // The rider must see which car is coming: prefer the active car of the requested class
        $vehicles = Vehicle::where('driver_id', $driverId)->where('is_active', true)->where('status', 'active')->get();
        $vehicle = $vehicles->firstWhere('vehicle_type_id', $ride->vehicle_type_id) ?? $vehicles->first();

        $ride->update([
            'driver_id' => $driverId,
            'vehicle_id' => $vehicle?->id,
            'status' => RideStatus::DriverAssigned,
            'gender_match_state' => $ride->unaccompanied_child
                ? 'matched_female'
                : ($ride->women_mode
                    ? ($driver->servesWomenMode() ? 'matched_female' : 'matched_male_consented')
                    : $ride->gender_match_state),
        ]);

        RideStatusHistory::create([
            'ride_id' => $ride->id,
            'status' => RideStatus::DriverAssigned->value,
            'created_at' => now(),
        ]);

        return $ride->fresh();
    }

    public function driverArrived(int $rideId): Ride
    {
        $ride = $this->rideRepo->findById($rideId);
        if (! $ride || $ride->status !== RideStatus::DriverAssigned) {
            throw new \RuntimeException('Invalid state transition');
        }

        // The waiting clock starts the moment the captain reaches the pickup: the cancellation
        // fee (10% after the free waiting minutes) is measured from here.
        $ride->update([
            'status' => RideStatus::DriverArrived,
            'waiting_started_at' => $ride->waiting_started_at ?? now(),
        ]);
        RideStatusHistory::create([
            'ride_id' => $ride->id,
            'status' => RideStatus::DriverArrived->value,
            'created_at' => now(),
        ]);

        Notification::create([
            'type' => 'driver_arrived',
            'notifiable_type' => User::class,
            'notifiable_id' => $ride->rider_id,
            'data' => ['ride_id' => $ride->id, 'message' => 'Your driver has arrived.'],
        ]);

        Realtime::emit(new DriverArrived($ride));

        return $ride->fresh();
    }

    public function startRide(int $rideId): Ride
    {
        $ride = $this->rideRepo->findById($rideId);
        if (! $ride || $ride->status !== RideStatus::DriverArrived) {
            throw new \RuntimeException('Invalid state transition');
        }

        // A child is only driven away once the captain has the pickup code from whoever handed the child over
        if ($ride->unaccompanied_child && $ride->pickup_code_verified_at === null) {
            throw new \RuntimeException('Enter the pickup code before starting the trip', 422);
        }

        $ride->update([
            'status' => RideStatus::RideStarted,
            'started_at' => now(),
        ]);
        RideStatusHistory::create([
            'ride_id' => $ride->id,
            'status' => RideStatus::RideStarted->value,
            'created_at' => now(),
        ]);

        Notification::create([
            'type' => 'ride_started',
            'notifiable_type' => User::class,
            'notifiable_id' => $ride->rider_id,
            'data' => ['ride_id' => $ride->id, 'message' => 'Your ride has started.'],
        ]);

        Realtime::emit(new RideStarted($ride));

        return $ride->fresh();
    }

    public function completeRide(int $rideId, float $actualDistanceKm, int $actualDurationMin, ?float $cashReceived = null, bool $creditChange = false): Ride
    {
        $ride = $this->rideRepo->findById($rideId);
        if (! $ride) {
            throw new \RuntimeException('Ride not found');
        }

        // The ride is not finished until the adult meeting the child gives the drop-off code
        if ($ride->unaccompanied_child && $ride->dropoff_code_verified_at === null) {
            throw new \RuntimeException('Enter the drop-off code before completing the trip', 422);
        }

        $ride = DB::transaction(function () use ($ride, $actualDistanceKm, $actualDurationMin, $cashReceived, $creditChange) {
            $lockedRide = Ride::where('id', $ride->id)->lockForUpdate()->first();
            if (! $lockedRide || $lockedRide->status !== RideStatus::RideStarted) {
                throw new \RuntimeException('Invalid state transition');
            }

            $lockedRide->update([
                'status' => RideStatus::RideCompleted,
                'actual_distance' => $actualDistanceKm,
                'actual_duration' => $actualDurationMin,
                'completed_at' => now(),
            ]);

            RideStatusHistory::create([
                'ride_id' => $lockedRide->id,
                'status' => RideStatus::RideCompleted->value,
                'created_at' => now(),
            ]);

            $this->paymentService->processPayment($lockedRide, $actualDistanceKm, $actualDurationMin, $cashReceived, $creditChange);

            AuditLogService::log(
                'ride_completed',
                null,
                null,
                Ride::class,
                $lockedRide->id,
                (float) ($lockedRide->actual_fare ?? 0),
                ['rider_id' => $lockedRide->rider_id, 'driver_id' => $lockedRide->driver_id]
            );

            Notification::create([
                'type' => 'ride_completed',
                'notifiable_type' => User::class,
                'notifiable_id' => $lockedRide->rider_id,
                'data' => ['ride_id' => $lockedRide->id, 'message' => 'Your ride has been completed.'],
            ]);

            if ($lockedRide->driver) {
                Notification::create([
                    'type' => 'ride_completed',
                    'notifiable_type' => User::class,
                    'notifiable_id' => $lockedRide->driver->user_id,
                    'data' => ['ride_id' => $lockedRide->id, 'message' => 'Ride completed.'],
                ]);
            }

            Realtime::emit(new RideCompleted($lockedRide));

            return $lockedRide->fresh();
        });

        app(LoyaltyService::class)->onRideCompleted($ride);

        return $ride;
    }

    public function cancelRide(int $rideId, ?string $reason = null, ?string $cancelledBy = null, ?int $reasonId = null, ?string $comment = null): Ride
    {
        $ride = $this->rideRepo->findById($rideId);
        if (! $ride || in_array($ride->status, [RideStatus::RideCompleted, RideStatus::Cancelled, RideStatus::RideStarted])) {
            throw new \RuntimeException('Invalid state transition');
        }

        $updateData = [
            'status' => RideStatus::Cancelled,
            'cancelled_at' => now(),
            'cancelled_by' => $cancelledBy,
            'cancellation_reason' => $reason,
        ];

        if ($reasonId) {
            $updateData['cancellation_reason_id'] = $reasonId;
        }
        if ($comment) {
            $updateData['cancellation_comment'] = $comment;
        }

        $ride->update($updateData);

        AuditLogService::log(
            'ride_cancelled',
            null,
            null,
            Ride::class,
            $ride->id,
            null,
            ['rider_id' => $ride->rider_id, 'driver_id' => $ride->driver_id, 'cancelled_by' => $cancelledBy, 'reason' => $reason]
        );

        RideStatusHistory::create([
            'ride_id' => $ride->id,
            'status' => RideStatus::Cancelled->value,
            'created_at' => now(),
            'metadata' => [
                'cancelled_by' => $cancelledBy,
                'reason' => $reason,
                'reason_id' => $reasonId,
                'comment' => $comment,
            ],
        ]);

        // Send cancellation notification to rider
        Notification::create([
            'type' => 'ride_cancelled',
            'notifiable_type' => User::class,
            'notifiable_id' => $ride->rider_id,
            'data' => [
                'ride_id' => $ride->id,
                'message' => $reason ? "Ride cancelled: {$reason}" : 'Ride was cancelled.',
            ],
        ]);

        // Notify driver if assigned
        if ($ride->driver_id) {
            Notification::create([
                'type' => 'ride_cancelled',
                'notifiable_type' => User::class,
                'notifiable_id' => $ride->driver->user_id,
                'data' => [
                    'ride_id' => $ride->id,
                    'message' => $reason ? "Ride cancelled by rider: {$reason}" : 'Ride was cancelled by rider.',
                ],
            ]);
        }

        return $ride->fresh();
    }
}
