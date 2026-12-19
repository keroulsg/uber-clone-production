<?php

namespace App\Http\Controllers\Api\Ride;

use App\Enums\RideStatus;
use App\Events\RideAccepted;
use App\Events\RideOfferedToDriver;
use App\Http\Controllers\Controller;
use App\Http\Resources\RideBriefResource;
use App\Http\Resources\RideResource;
use App\Models\DriverDebt;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\RideBid;
use App\Models\RideDriverOffer;
use App\Models\User;
use App\Repositories\DriverRepository;
use App\Repositories\RideRepository;
use App\Repositories\VehicleTypeRepository;
use App\Repositories\WalletRepository;
use App\Services\ChildRideService;
use App\Services\DriverDebtService;
use App\Services\FareCalculationService;
use App\Services\NegotiationService;
use App\Services\PaymentService;
use App\Services\RideService;
use App\Services\RideStationaryService;
use App\Support\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DriverRideController extends Controller
{
    public function __construct(
        private RideService $rideService,
        private PaymentService $paymentService,
        private FareCalculationService $fareCalc,
        private RideRepository $rideRepo,
        private DriverRepository $driverRepo,
        private VehicleTypeRepository $vehicleTypeRepo,
        private WalletRepository $walletRepo,
    ) {}

    public function pending(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        // No queue worker on shared hosting: the captain's poll drives dispatch, expiry and retries
        app(\App\Services\DispatchTick::class)->run();

        $pendingOffers = RideDriverOffer::where('driver_id', $driver->id)
            ->where('status', 'pending')
            ->where('created_at', '<', now()->subSeconds(60))
            ->get();

        foreach ($pendingOffers as $offer) {
            $ride = $this->rideRepo->findById($offer->ride_id);
            if ($ride) {
                $this->rideService->processDriverOffers($ride);
            }
        }

        $offerRideIds = RideDriverOffer::where('driver_id', $driver->id)
            ->where('status', 'pending')
            ->pluck('ride_id');

        $offerAges = RideDriverOffer::where('driver_id', $driver->id)->where('status', 'pending')->get()
            ->mapWithKeys(fn ($o) => [$o->ride_id => (int) $o->created_at->diffInSeconds(now())])->all();

        $rides = Ride::with('rider', 'vehicleType')
            ->whereIn('id', $offerRideIds)
            ->where('status', RideStatus::SearchingDriver)
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data' => RideResource::collection($rides),
            // Same card payload the realtime ride.offer event carries, so a restarted app can rebuild its request screen
            'offers' => $rides->map(function ($r) use ($driver) {
                $left = (int) max(1, $this->rideService->offerTtl($r) - ($offerAges[$r->id] ?? 0));

                return RideOfferedToDriver::payloadFor($r, $driver, $left);
            })->values(),
        ]);
    }

    public function accept(int $rideId, Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        if (app(DriverDebtService::class)->isLocked($driver->id)) {
            return response()->json(['success' => false, 'error_code' => 'DEBT_LIMIT_REACHED', 'message' => 'Your account is locked until you pay the platform commission.'], 403);
        }

        $rideForPay = Ride::find($rideId);
        if ($rideForPay && $rideForPay->payment_method === 'instapay' && ! $driver->payout_phone) {
            return response()->json(['success' => false, 'error_code' => 'INSTAPAY_NUMBER_MISSING', 'message' => 'This rider pays by InstaPay. Add your InstaPay number in your profile first.'], 422);
        }

        $activeRide = $this->rideRepo->findActiveByDriver($driver->id);
        if ($activeRide) {
            return response()->json(['success' => false, 'message' => 'You already have an active ride'], 409);
        }

        $target = Ride::find($rideId);
        if ($target && $target->fare_mode === 'negotiated') {
            // Negotiated rides are never assigned by the driver alone: accepting means bidding at the rider's price
            return $this->bid($rideId, $request);
        }

        try {
            $ride = DB::transaction(function () use ($rideId, $driver) {
                $lockedRide = Ride::where('id', $rideId)->lockForUpdate()->first();
                if (! $lockedRide) {
                    throw new \RuntimeException('Ride not found', 404);
                }

                if ($lockedRide->status !== RideStatus::SearchingDriver) {
                    throw new \RuntimeException('Ride is no longer available', 409);
                }

                $offer = RideDriverOffer::where('ride_id', $lockedRide->id)
                    ->where('driver_id', $driver->id)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->first();

                if (! $offer) {
                    throw new \RuntimeException('No pending offer for this ride', 403);
                }

                $lockedRide = $this->rideService->acceptRide($lockedRide, $driver->id);

                return $lockedRide;
            });

            Notification::create([
                'type' => 'ride_accepted',
                'notifiable_type' => User::class,
                'notifiable_id' => $ride->rider_id,
                'data' => ['ride_id' => $ride->id, 'driver_id' => $driver->id, 'message' => 'A driver has accepted your ride.'],
            ]);

            Realtime::emit(new RideAccepted($ride));

            return response()->json([
                'success' => true,
                'message' => 'Ride accepted',
                'data' => new RideResource($ride->fresh()->load('rider', 'vehicleType', 'driver.user', 'vehicle')),
            ]);
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            if ($code < 100 || $code >= 600) {
                $code = 400;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
        }
    }

    /** Negotiated rides: bid the rider's price (no amount) or counter with an amount. */
    public function bid(int $rideId, Request $request): JsonResponse
    {
        $request->validate(['amount' => 'nullable|numeric|min:1']);

        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }
        if (app(DriverDebtService::class)->isLocked($driver->id)) {
            return response()->json(['success' => false, 'error_code' => 'DEBT_LIMIT_REACHED', 'message' => 'Your account is locked until you pay the platform commission.'], 403);
        }
        if ($this->rideRepo->findActiveByDriver($driver->id)) {
            return response()->json(['success' => false, 'message' => 'You already have an active ride'], 409);
        }

        try {
            $bid = app(NegotiationService::class)->bid(
                $rideId,
                $driver,
                $request->filled('amount') ? (float) $request->input('amount') : null,
            );
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            if ($code < 100 || $code >= 600) {
                $code = 400;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
        }

        return response()->json([
            'success' => true,
            'message' => 'Bid sent. Waiting for the rider to choose.',
            'data' => ['id' => $bid->id, 'ride_id' => $bid->ride_id, 'amount' => (float) $bid->amount, 'kind' => $bid->kind, 'status' => $bid->status],
        ], 201);
    }

    public function reject(int $rideId, Request $request): JsonResponse
    {
        try {
            DB::transaction(function () use ($rideId, $request) {
                $driver = $this->driverRepo->findByUserId($request->user()->id);
                if (! $driver) {
                    throw new \RuntimeException('Driver not found', 404);
                }

                $offer = RideDriverOffer::where('ride_id', $rideId)
                    ->where('driver_id', $driver->id)
                    ->lockForUpdate()
                    ->first();

                if (! $offer) {
                    throw new \RuntimeException('No pending offer for this ride', 404);
                }

                if (! in_array($offer->status, ['pending', 'bid'], true)) {
                    throw new \RuntimeException('Offer is not pending', 400);
                }

                $offer->update(['status' => 'rejected']);
                RideBid::where('ride_id', $rideId)->where('driver_id', $driver->id)->where('status', 'pending')->update(['status' => 'rejected']);

                $ride = Ride::where('id', $rideId)->lockForUpdate()->first();
                if ($ride && $ride->status === RideStatus::SearchingDriver) {
                    $this->rideService->processDriverOffers($ride);
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Ride rejected',
            ]);
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            if ($code < 100 || $code >= 600) {
                $code = 400;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
        }
    }

    public function arrived(int $rideId, Request $request): JsonResponse
    {
        try {
            $driver = $this->driverRepo->findByUserId($request->user()->id);
            if (! $driver) {
                return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
            }

            $ride = $this->rideRepo->findById($rideId);
            if (! $ride) {
                return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
            }
            if ($ride->driver_id !== $driver->id) {
                return response()->json(['success' => false, 'message' => 'This ride is not assigned to you'], 403);
            }

            $ride = $this->rideService->driverArrived($rideId);

            return response()->json([
                'success' => true,
                'data' => new RideResource($ride),
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function start(int $rideId, Request $request): JsonResponse
    {
        try {
            $driver = $this->driverRepo->findByUserId($request->user()->id);
            if (! $driver) {
                return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
            }

            $ride = $this->rideRepo->findById($rideId);
            if (! $ride) {
                return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
            }
            if ($ride->driver_id !== $driver->id) {
                return response()->json(['success' => false, 'message' => 'This ride is not assigned to you'], 403);
            }

            $ride = $this->rideService->startRide($rideId);

            return response()->json([
                'success' => true,
                'data' => new RideResource($ride),
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    /** Child ride: the captain types the code given by whoever hands the child over. */
    public function pickupCode(int $rideId, Request $request): JsonResponse
    {
        $request->validate(['code' => 'required|string|max:8']);

        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $ride = Ride::find($rideId);
        if (! $ride || (int) $ride->driver_id !== (int) $driver->id) {
            return response()->json(['success' => false, 'message' => 'This ride is not assigned to you'], 403);
        }

        try {
            $ride = app(ChildRideService::class)->verifyPickup($ride, (string) $request->input('code'));
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            if ($code < 100 || $code >= 600) {
                $code = 400;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
        }

        return response()->json(['success' => true, 'message' => 'Pickup code accepted', 'data' => new RideResource($ride)]);
    }

    /** Child ride: the adult meeting the child gives the code that ends the trip. */
    public function dropoffCode(int $rideId, Request $request): JsonResponse
    {
        $request->validate(['code' => 'required|string|max:8']);

        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $ride = Ride::find($rideId);
        if (! $ride || (int) $ride->driver_id !== (int) $driver->id) {
            return response()->json(['success' => false, 'message' => 'This ride is not assigned to you'], 403);
        }

        try {
            $ride = app(ChildRideService::class)->verifyDropoff($ride, (string) $request->input('code'));
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            if ($code < 100 || $code >= 600) {
                $code = 400;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
        }

        return response()->json(['success' => true, 'message' => 'Drop-off code accepted', 'data' => new RideResource($ride)]);
    }

    /** Child ride: a stop or a detour is asked for, never taken on his own. */
    public function requestStop(int $rideId, Request $request): JsonResponse
    {
        $request->validate(['reason' => 'required|string|max:200']);

        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $ride = Ride::find($rideId);
        if (! $ride || (int) $ride->driver_id !== (int) $driver->id) {
            return response()->json(['success' => false, 'message' => 'This ride is not assigned to you'], 403);
        }

        try {
            $ride = app(ChildRideService::class)->requestStop($ride, (string) $request->input('reason'));
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            if ($code < 100 || $code >= 600) {
                $code = 400;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
        }

        return response()->json(['success' => true, 'message' => 'The guardian has been asked to allow the stop', 'data' => new RideResource($ride)]);
    }

    /** The captain confirms he is still with the rider after the "are you still there?" check. */
    public function stationaryAck(int $rideId, Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $ride = Ride::find($rideId);
        if (! $ride || (int) $ride->driver_id !== (int) $driver->id) {
            return response()->json(['success' => false, 'message' => 'This ride is not assigned to you'], 403);
        }

        $service = app(RideStationaryService::class);

        if (! $service->isActive($ride)) {
            return response()->json(['success' => false, 'message' => 'This ride is not active'], 422);
        }

        $ride = $service->ack($ride);

        return response()->json([
            'success' => true,
            'message' => 'Thanks, the check is cleared',
            'data' => $service->state($ride),
        ]);
    }

    public function complete(int $rideId, Request $request): JsonResponse
    {
        try {
            $driver = $this->driverRepo->findByUserId($request->user()->id);
            if (! $driver) {
                return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
            }

            $ride = $this->rideRepo->findById($rideId);
            if (! $ride) {
                return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
            }
            if ($ride->driver_id !== $driver->id) {
                return response()->json(['success' => false, 'message' => 'This ride is not assigned to you'], 403);
            }

            // Already completed — return 200 with existing data
            if ($ride->status === RideStatus::RideCompleted) {
                return response()->json([
                    'success' => true,
                    'message' => 'Ride already completed',
                    'data' => new RideResource($ride->load('driver.user', 'vehicleType', 'vehicle', 'payment')),
                ]);
            }

            // Backend is source of truth for distance/duration — ignore driver-provided values
            $actualDistance = (float) ($ride->estimated_distance ?? 0);
            $actualDuration = (int) ($ride->estimated_duration ?? 0);

            // Wallet balance check before completing
            if ($ride->payment_method === 'wallet') {
                $vehicleType = $ride->vehicleType ?? ($ride->vehicle_type_id ? $this->vehicleTypeRepo->findById($ride->vehicle_type_id) : null);
                if ($vehicleType) {
                    $estimatedFare = $this->fareCalc->calculateEstimatedFare($vehicleType, $actualDistance, $actualDuration, $ride->vehicle);
                    $requiredAmount = $ride->agreed_fare !== null ? (float) $ride->agreed_fare : (float) ($estimatedFare['total_fare'] ?? 0);
                    $currentBalance = $this->walletRepo->getBalance($ride->rider_id);
                    if ($currentBalance < $requiredAmount) {
                        return response()->json([
                            'success' => false,
                            'error_code' => 'INSUFFICIENT_WALLET_BALANCE',
                            'message' => 'Insufficient wallet balance. Please choose cash or top up wallet.',
                            'data' => [
                                'current_balance' => $currentBalance,
                                'required_amount' => $requiredAmount,
                            ],
                        ], 402);
                    }
                }
            }

            // Cash validation
            $cashReceived = $request->input('cash_received');
            $creditChange = $request->boolean('credit_change', false);
            if ($ride->payment_method === 'cash' && $cashReceived !== null) {
                $vehicleType = $ride->vehicleType ?? ($ride->vehicle_type_id ? $this->vehicleTypeRepo->findById($ride->vehicle_type_id) : null);
                if ($vehicleType) {
                    $estimatedFare = $this->fareCalc->calculateEstimatedFare($vehicleType, $actualDistance, $actualDuration, $ride->vehicle);
                    $totalFare = $ride->agreed_fare !== null ? round((float) $ride->agreed_fare, 2) : round(max($estimatedFare['total_fare'] ?? 0, 0), 2);
                    $cashReceived = (float) $cashReceived;
                    if ($cashReceived < $totalFare) {
                        return response()->json([
                            'success' => false,
                            'error_code' => 'CASH_UNDERPAID',
                            'message' => 'Cash received is less than total fare. Please collect the full fare.',
                            'data' => [
                                'total_fare' => $totalFare,
                                'cash_received' => $cashReceived,
                            ],
                        ], 400);
                    }
                }
            }

            $ride = $this->rideService->completeRide(
                $rideId,
                $actualDistance,
                $actualDuration,
                $cashReceived !== null ? (float) $cashReceived : null,
                $creditChange
            );

            $ride->refresh();

            return response()->json([
                'success' => true,
                'data' => new RideResource($ride->load('driver.user', 'vehicleType', 'vehicle', 'payment')),
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            Log::error('Ride complete failed', ['ride_id' => $rideId, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'An unexpected error occurred'], 500);
        }
    }

    public function summary(int $rideId, Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $ride = $this->rideRepo->findById($rideId);
        if (! $ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }
        if ($ride->driver_id !== $driver->id) {
            return response()->json(['success' => false, 'message' => 'This ride is not assigned to you'], 403);
        }

        // Server values only: a client-sent distance must never feed the fare
        $actualDistance = (float) ($ride->estimated_distance ?? 0);
        $actualDuration = (int) ($ride->estimated_duration ?? 0);

        $vehicleType = $ride->vehicleType ?? ($ride->vehicle_type_id ? $this->vehicleTypeRepo->findById($ride->vehicle_type_id) : null);
        $vehicle = $ride->vehicle;

        if (! $vehicleType) {
            return response()->json(['success' => false, 'message' => 'Ride has no vehicle type assigned'], 400);
        }

        $fareBreakdown = $this->fareCalc->calculateEstimatedFare($vehicleType, $actualDistance, $actualDuration, $vehicle);

        if ($ride->agreed_fare !== null) {
            $rate = (float) ($fareBreakdown['commission_rate'] ?? 0) / 100;
            $fareBreakdown['total_fare'] = round((float) $ride->agreed_fare, 2);
            $fareBreakdown['company_commission'] = round($fareBreakdown['total_fare'] * $rate, 2);
            $fareBreakdown['driver_amount'] = round($fareBreakdown['total_fare'] - $fareBreakdown['company_commission'], 2);
        }

        $outstandingDebt = DriverDebt::where('driver_id', $driver->id)
            ->whereNull('paid_at')
            ->sum('amount');

        $rideData = new RideResource($ride);

        return response()->json([
            'success' => true,
            'data' => [
                'ride_id' => (int) $ride->id,
                'booking_id' => $rideData['bookingId'] ?? ('RIDE-'.str_pad((string) $ride->id, 6, '0', STR_PAD_LEFT)),
                'actual_distance' => $actualDistance,
                'actual_duration' => $actualDuration,
                'fare_breakdown' => $fareBreakdown,
                'driver_outstanding_debt' => (float) $outstandingDebt,
                'payment_method' => $ride->payment_method ?? 'wallet',
            ],
        ]);
    }

    public function current(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $ride = $this->rideRepo->findActiveByDriver($driver->id);

        if (! $ride) {
            return response()->json(['success' => true, 'data' => null]);
        }

        return response()->json([
            'success' => true,
            'data' => new RideResource($ride),
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $driver = $this->driverRepo->findByUserId($request->user()->id);
        if (! $driver) {
            return response()->json(['success' => false, 'message' => 'Driver not found'], 404);
        }

        $paginator = Ride::where('driver_id', $driver->id)
            ->with('rider', 'vehicleType', 'payment')
            ->latest()
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => [
                'data' => RideBriefResource::collection($paginator->items()),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }
}
