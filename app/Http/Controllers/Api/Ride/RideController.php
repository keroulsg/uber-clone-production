<?php

namespace App\Http\Controllers\Api\Ride;

use App\DTOs\CreateRideDTO;
use App\Enums\RideStatus;
use App\Events\RideCancelled;
use App\Events\RideRequested;
use App\Http\Controllers\Api\IntercityRouteController;
use App\Http\Controllers\Controller;
use App\Http\Requests\CancelRideRequest;
use App\Http\Requests\CreateRideRequest;
use App\Http\Resources\RideBriefResource;
use App\Http\Resources\RideResource;
use App\Jobs\DispatchRide;
use App\Models\Driver;
use App\Models\InstapayConfirmation;
use App\Models\IntercityRoute;
use App\Models\LedgerEntry;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Ride;
use App\Models\Rider;
use App\Models\RiderPenalty;
use App\Models\RideStatusHistory;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Wallet;
use App\Repositories\DriverRepository;
use App\Repositories\RideRepository;
use App\Repositories\VehicleTypeRepository;
use App\Services\AuditLogService;
use App\Services\ChildRideService;
use App\Services\EtaService;
use App\Services\FareCalculationService;
use App\Services\FareQuoteService;
use App\Services\FeatureFlagService;
use App\Services\Hex\HexDispatchService;
use App\Services\IntercityQuoteService;
use App\Services\Location\DriverLocationService;
use App\Services\NegotiationService;
use App\Services\PromoService;
use App\Services\RideService;
use App\Services\ServiceAreaService;
use App\Support\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RideController extends Controller
{
    public function __construct(
        private RideService $rideService,
        private FareCalculationService $fareCalc,
        private RideRepository $rideRepo,
        private VehicleTypeRepository $vehicleTypeRepo,
        private DriverRepository $driverRepo,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Ride::where('rider_id', $request->user()->id)
            ->with('driver.user', 'vehicleType', 'payment');

        // Status filter
        if ($request->filled('status') && $request->input('status') !== 'all') {
            $statusMap = [
                'completed' => ['ride_completed', 'completed'],
                'cancelled' => ['cancelled'],
                'in_progress' => ['pending', 'searching_driver', 'driver_assigned', 'driver_arrived', 'ride_started'],
            ];
            if (isset($statusMap[$request->input('status')])) {
                $query->whereIn('status', $statusMap[$request->input('status')]);
            }
        }

        // Date range filter
        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->input('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->input('to'));
        }

        // Search by booking ID
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('booking_id', 'like', "%{$search}%")
                    ->orWhere('id', $search);
            });
        }

        $perPage = min((int) $request->input('per_page', 20), 100);

        $paginator = $query->latest()->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => [
                'data' => RideBriefResource::collection($paginator->items()),
                'meta' => [
                    'currentPage' => $paginator->currentPage(),
                    'lastPage' => $paginator->lastPage(),
                    'perPage' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'from' => $paginator->firstItem() ?? 0,
                    'to' => $paginator->lastItem() ?? 0,
                ],
            ],
        ]);
    }

    public function store(CreateRideRequest $request): JsonResponse
    {
        $rider = Rider::where('user_id', $request->user()->id)->firstOrFail();
        if ($request->input('trip_type') === 'intercity') {
            return $this->storeIntercity($request);
        }
        $dto = CreateRideDTO::fromRequest($request->validated(), $request->user()->id);

        $unaccompanied = $request->boolean('unaccompanied_child');
        $childAge = $request->filled('child_passenger_age') ? (int) $request->input('child_passenger_age') : null;

        // Child rides are their own switch, off until the admin turns them on: the app hides the option.
        if ($unaccompanied && ! app(ChildRideService::class)->enabled()) {
            return response()->json([
                'success' => false,
                'error_code' => 'CHILD_RIDES_DISABLED',
                'message' => 'Rides for a child travelling alone are not open yet.',
            ], 403);
        }

        if ($unaccompanied && $childAge !== null) {
            $min = (int) config('women_mode.min_unaccompanied_age', 6);
            $max = (int) config('women_mode.max_unaccompanied_age', 17);
            if ($childAge < $min || $childAge > $max) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'CHILD_AGE_OUT_OF_RANGE',
                    'message' => "A child travelling alone must be between {$min} and {$max}.",
                ], 422);
            }
        }

        // A child travelling alone is always matched like women's mode: a female captain unless she says otherwise
        $womenMode = $request->boolean('women_mode') || $unaccompanied;

        if ($request->boolean('child_seat_required') && ! $request->boolean('with_children')) {
            return response()->json([
                'success' => false,
                'error_code' => 'CHILD_SEAT_WITHOUT_CHILDREN',
                'message' => 'A child seat only applies when you are travelling with children.',
            ], 422);
        }

        $paymentMethod = $dto->paymentMethod ?? config('payments.default_method', 'cash');
        $featureService = app(FeatureFlagService::class);
        if ($paymentMethod === 'cash' && ! $featureService->isEnabled('cash_payments')) {
            return response()->json(['success' => false, 'message' => 'Cash payments are currently disabled'], 403);
        }
        if ($paymentMethod === 'wallet' && (! config('payments.wallet_enabled') || ! $featureService->isEnabled('wallet_payments'))) {
            return response()->json(['success' => false, 'message' => 'Wallet payments are currently disabled'], 403);
        }

        $vehicleType = $this->vehicleTypeRepo->findById($dto->vehicleTypeId);
        if (! $vehicleType) {
            return response()->json(['success' => false, 'message' => 'Vehicle type not found'], 422);
        }

        $areas = app(ServiceAreaService::class);
        foreach ([[$dto->pickupLatitude, $dto->pickupLongitude, 'Pickup'], [$dto->destinationLatitude, $dto->destinationLongitude, 'Destination']] as [$lat, $lng, $label]) {
            if (! $areas->contains($lat, $lng)) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OUTSIDE_SERVICE_AREA',
                    'message' => "{$label} is outside our service area (Cairo and Giza).",
                ], 422);
            }
        }

        $quote = app(FareQuoteService::class)->quote(
            $vehicleType,
            $dto->pickupLatitude,
            $dto->pickupLongitude,
            $dto->destinationLatitude,
            $dto->destinationLongitude,
            (bool) $dto->femaleDriverPreferred || $request->boolean('women_mode'),
        );
        $distance = $quote['distance_km'];
        $duration = $quote['duration_min'];
        $fare = $quote['fare'];

        if ($distance > (float) config('routing.max_local_trip_km', 80)) {
            return response()->json(['success' => false, 'message' => 'Pickup and destination are too far apart'], 422);
        }

        $scheduledAt = null;
        if ($request->filled('scheduled_at')) {
            $scheduledAt = Carbon::parse($request->input('scheduled_at'));
            $min = now()->addMinutes((int) config('scheduling.min_lead_minutes', 15));
            $max = now()->addDays((int) config('scheduling.max_lead_days', 7));
            if ($scheduledAt->lt($min) || $scheduledAt->gt($max)) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'SCHEDULE_OUT_OF_RANGE',
                    'message' => 'Pick a pickup time between '.config('scheduling.min_lead_minutes', 15).' minutes and '.config('scheduling.max_lead_days', 7).' days from now.',
                ], 422);
            }
            $open = Ride::where('rider_id', $request->user()->id)->where('status', RideStatus::Scheduled)->count();
            if ($open >= (int) config('scheduling.max_open_per_rider', 5)) {
                return response()->json(['success' => false, 'error_code' => 'TOO_MANY_SCHEDULED', 'message' => 'You have too many scheduled rides. Cancel one first.'], 422);
            }
        }

        $negotiated = $request->input('fare_mode') === 'negotiated';
        $offered = $negotiated ? round((float) $request->input('offered_fare'), 2) : null;
        if ($negotiated) {
            $b = app(NegotiationService::class)->bounds((float) $fare['total_fare']);
            if ($offered < $b['min'] || $offered > $b['max']) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OFFER_OUT_OF_RANGE',
                    'message' => "Your price must be between {$b['min']} and {$b['max']} EGP for this trip.",
                    'data' => $b,
                ], 422);
            }
        }

        $promoCode = trim((string) $request->input('promo_code', ''));
        $promo = ['valid' => false, 'code' => null, 'discount' => 0.0, 'message' => ''];
        if ($promoCode !== '') {
            $promo = app(PromoService::class)->quote($promoCode, (float) $fare['total_fare']);
        }
        $promoDiscount = $promo['valid'] ? (float) $promo['discount'] : 0.0;
        $netFare = round((float) $fare['total_fare'] - $promoDiscount, 2);

        $ride = Ride::create([
            'booking_id' => 'RIDE-'.strtoupper(Str::random(10)),
            'rider_id' => $request->user()->id,
            'pickup_latitude' => $dto->pickupLatitude,
            'pickup_longitude' => $dto->pickupLongitude,
            'pickup_address' => $dto->pickupAddress,
            'destination_latitude' => $dto->destinationLatitude,
            'destination_longitude' => $dto->destinationLongitude,
            'destination_address' => $dto->destinationAddress,
            'vehicle_type_id' => $dto->vehicleTypeId,
            'payment_method' => $paymentMethod,
            'status' => $scheduledAt ? RideStatus::Scheduled : RideStatus::SearchingDriver,
            'scheduled_at' => $scheduledAt,
            'female_driver_preferred' => $dto->femaleDriverPreferred,
            'women_mode' => $womenMode,
            'male_captain_consent' => $request->boolean('male_captain_consent'),
            'gender_match_state' => $womenMode
                ? ($request->boolean('male_captain_consent') ? 'consented' : 'searching_female')
                : null,
            'with_children' => $request->boolean('with_children'),
            'child_count' => $request->filled('child_count') ? (int) $request->input('child_count') : null,
            'child_seat_required' => $request->boolean('child_seat_required'),
            'unaccompanied_child' => $unaccompanied,
            'child_passenger_name' => $request->input('child_passenger_name'),
            'child_passenger_age' => $childAge,
            'estimated_fare' => $netFare,
            'agreed_fare' => $negotiated ? null : $netFare,
            'promo_code' => $promo['valid'] ? $promo['code'] : null,
            'promo_discount' => $promoDiscount > 0 ? $promoDiscount : null,
            'fare_mode' => $negotiated ? 'negotiated' : 'fixed',
            'offered_fare' => $offered,
            'surge_multiplier' => $quote['surge_multiplier'],
            'estimated_distance' => $distance,
            'estimated_duration' => $duration,
            // What the rider was quoted and why, frozen at booking so later rate changes never rewrite history
            'pricing_snapshot' => [
                'kind' => 'metered',
                'quoted_at' => now()->toIso8601String(),
                'breakdown' => $fare,
                'distance_km' => $distance,
                'duration_min' => $duration,
                'surge_multiplier' => $quote['surge_multiplier'],
                'vehicle_type' => $vehicleType->only(['id', 'slug', 'base_fare', 'per_km_rate', 'per_minute_rate', 'minimum_fare', 'commission_rate']),
                'fare_mode' => $negotiated ? 'negotiated' : 'fixed',
                'offered_fare' => $offered,
                'scheduled_at' => $scheduledAt?->toIso8601String(),
            ],
        ]);

        RideStatusHistory::create([
            'ride_id' => $ride->id,
            'status' => ($scheduledAt ? RideStatus::Scheduled : RideStatus::SearchingDriver)->value,
            'created_at' => now(),
        ]);

        if ($promo['valid']) {
            app(PromoService::class)->consume((string) $promo['code']);
        }

        // A child travelling alone: the handover codes and the guardian's live link exist before anyone is offered the ride
        if ($ride->unaccompanied_child) {
            $ride = app(ChildRideService::class)->prepare($ride);
        }

        if ($scheduledAt) {
            // Nothing is dispatched now: rides:release-scheduled starts the driver search shortly before pickup.
            Notification::create([
                'type' => 'ride_scheduled',
                'notifiable_type' => User::class,
                'notifiable_id' => $request->user()->id,
                'data' => ['ride_id' => $ride->id, 'status' => 'scheduled', 'scheduled_at' => $scheduledAt->toIso8601String(), 'message' => 'Your ride is scheduled.'],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Ride scheduled',
                'data' => new RideResource($ride->fresh()->load('vehicleType', 'rider')),
            ], 201);
        }

        // Single dispatch path. On a real queue the search runs in a worker so the booking request
        // returns at once; with the sync driver (tests, local) it still runs inline.
        $offer = null;
        if (config('queue.default') === 'sync') {
            $offer = $this->rideService->dispatchRide($ride);
        } else {
            // After the response is sent, in this same process: the first offer does not wait for a worker poll.
            // The delayed follow-ups (offer expiry, retries) still run on the queue worker.
            config('dispatch.after_response', true)
                ? DispatchRide::dispatchAfterResponse($ride->id)
                : DispatchRide::dispatch($ride->id)->afterCommit();
        }

        // Broadcast ride requested event
        Realtime::emit(new RideRequested($ride));

        // Create ride requested notification for rider
        Notification::create([
            'type' => 'ride_requested',
            'notifiable_type' => User::class,
            'notifiable_id' => $request->user()->id,
            'data' => ['ride_id' => $ride->id, 'status' => 'searching_driver', 'message' => 'Your ride has been requested.'],
        ]);

        $responseData = [
            'success' => true,
            'message' => 'Ride created',
            'data' => new RideResource($ride->fresh()->load('vehicleType', 'rider')),
        ];

        if (! $offer && config('queue.default') === 'sync') {
            $responseData['no_driver_message'] = 'No nearby eligible drivers available';
        }

        return response()->json($responseData, 201);
    }

    /** Inter-governorate trip: priced from the real road distance with the fare formula (a stored route price is only an optional override). */
    private function storeIntercity(CreateRideRequest $request): JsonResponse
    {
        $route = $request->filled('intercity_route_id') ? IntercityRoute::with('originArea', 'vehicleType')->find($request->input('intercity_route_id')) : null;
        if ($request->filled('intercity_route_id') && (! $route || ! $route->is_active)) {
            return response()->json(['success' => false, 'error_code' => 'ROUTE_UNAVAILABLE', 'message' => 'This route is not available'], 422);
        }
        if ($route && $request->filled('vehicle_type_id') && (int) $request->input('vehicle_type_id') !== (int) $route->vehicle_type_id) {
            return response()->json(['success' => false, 'error_code' => 'ROUTE_VEHICLE_MISMATCH', 'message' => 'This route is priced for a different vehicle type'], 422);
        }
        $type = $route ? $route->vehicleType : VehicleType::query()->find((int) $request->input('vehicle_type_id'));
        $dLat = $route ? (float) $route->destination_latitude : (float) $request->input('destination_latitude');
        $dLng = $route ? (float) $route->destination_longitude : (float) $request->input('destination_longitude');

        $pLat = (float) $request->input('pickup_latitude');
        $pLng = (float) $request->input('pickup_longitude');
        $area = app(ServiceAreaService::class)->areaFor($pLat, $pLng);
        if ($route && (! $area || $area->id !== $route->origin_area_id)) {
            return response()->json([
                'success' => false,
                'error_code' => 'PICKUP_OUTSIDE_ROUTE_ORIGIN',
                'message' => 'Pickup must be inside '.($route->originArea?->name ?? 'the route origin').' for this route.',
            ], 422);
        }
        if ($err = IntercityRouteController::checkTrip($pLat, $pLng, $dLat, $dLng)) {
            return $err;
        }
        $quote = app(IntercityQuoteService::class)->quote($type, $pLat, $pLng, $dLat, $dLng, $route);
        if ($err = IntercityRouteController::checkDistance($quote['distance_km'])) {
            return $err;
        }

        $paymentMethod = $request->input('payment_method') ?? config('payments.default_method', 'cash');
        $featureService = app(FeatureFlagService::class);
        if ($paymentMethod === 'cash' && ! $featureService->isEnabled('cash_payments')) {
            return response()->json(['success' => false, 'message' => 'Cash payments are currently disabled'], 403);
        }

        $price = $quote['fare'];
        $ride = Ride::create([
            'booking_id' => 'RIDE-'.strtoupper(Str::random(10)),
            'rider_id' => $request->user()->id,
            'pickup_latitude' => $pLat,
            'pickup_longitude' => $pLng,
            'pickup_address' => $request->input('pickup_address'),
            'destination_latitude' => $dLat,
            'destination_longitude' => $dLng,
            'destination_address' => $request->input('destination_address') ?: $route?->destination_name,
            'vehicle_type_id' => $type->id,
            'payment_method' => $paymentMethod,
            'status' => RideStatus::SearchingDriver,
            'estimated_fare' => $price,
            'agreed_fare' => $price,
            'fare_mode' => 'fixed',
            'trip_type' => 'intercity',
            'intercity_route_id' => $route?->id,
            'surge_multiplier' => $quote['surge_multiplier'] ?? 1,
            'estimated_distance' => $quote['distance_km'],
            'estimated_duration' => $quote['duration_min'],
            'pricing_snapshot' => [
                'kind' => 'intercity_formula',
                'quoted_at' => now()->toIso8601String(),
                'route_id' => $route?->id,
                'route_price' => $route ? (float) $route->price : null,
                'price_source' => $quote['price_source'],
                'surge_multiplier' => $quote['surge_multiplier'] ?? 1,
                'route_provider' => $quote['route_provider'],
                'distance_km' => $quote['distance_km'],
                'duration_min' => $quote['duration_min'],
                'fare' => $price,
            ],
        ]);

        RideStatusHistory::create([
            'ride_id' => $ride->id,
            'status' => RideStatus::SearchingDriver->value,
            'created_at' => now(),
        ]);

        $offer = null;
        if (config('queue.default') === 'sync') {
            $offer = $this->rideService->dispatchRide($ride);
        } else {
            // After the response is sent, in this same process: the first offer does not wait for a worker poll.
            // The delayed follow-ups (offer expiry, retries) still run on the queue worker.
            config('dispatch.after_response', true)
                ? DispatchRide::dispatchAfterResponse($ride->id)
                : DispatchRide::dispatch($ride->id)->afterCommit();
        }
        Realtime::emit(new RideRequested($ride));

        $responseData = [
            'success' => true,
            'message' => 'Ride created',
            'data' => new RideResource($ride->fresh()->load('vehicleType', 'rider')),
        ];
        if (! $offer && config('queue.default') === 'sync') {
            $responseData['no_driver_message'] = 'No nearby eligible drivers available';
        }

        return response()->json($responseData, 201);
    }

    public function show(int $id, Request $request): JsonResponse
    {
        $ride = $this->rideRepo->findById($id);

        if (! $ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        if ($ride->rider_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => new RideResource($ride),
        ]);
    }

    public function scheduled(Request $request): JsonResponse
    {
        $rides = Ride::with('vehicleType')->where('rider_id', $request->user()->id)
            ->where('status', RideStatus::Scheduled)->orderBy('scheduled_at')->get();

        return response()->json(['success' => true, 'data' => RideResource::collection($rides)]);
    }

    public function current(Request $request): JsonResponse
    {
        // The rider app polls this: keep dispatch moving without a queue worker
        app(\App\Services\DispatchTick::class)->run();

        $ride = $this->rideRepo->findActiveByRider($request->user()->id);

        if (! $ride) {
            return response()->json(['success' => true, 'data' => null]);
        }

        return response()->json([
            'success' => true,
            'data' => new RideResource($ride),
        ]);
    }

    public function estimateFare(Request $request): JsonResponse
    {
        // Distance, duration, surge and surcharges are computed on the server. Any
        // distance/duration/surge/fuel fields a client still sends are ignored.
        $request->validate([
            'vehicle_type_id' => 'required|exists:vehicle_types,id',
            'pickup_latitude' => 'required|numeric|between:-90,90',
            'pickup_longitude' => 'required|numeric|between:-180,180',
            'destination_latitude' => 'required|numeric|between:-90,90',
            'destination_longitude' => 'required|numeric|between:-180,180',
            'is_female' => 'nullable|boolean',
        ]);

        $vehicleType = $this->vehicleTypeRepo->findById($request->input('vehicle_type_id'));

        if (! $vehicleType) {
            return response()->json(['success' => false, 'message' => 'Vehicle type not found'], 404);
        }

        $areas = app(ServiceAreaService::class);
        foreach (['pickup', 'destination'] as $point) {
            if (! $areas->contains((float) $request->input("{$point}_latitude"), (float) $request->input("{$point}_longitude"))) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OUTSIDE_SERVICE_AREA',
                    'message' => ucfirst($point).' is outside our service area (Cairo and Giza).',
                ], 422);
            }
        }

        $quote = app(FareQuoteService::class)->quote(
            $vehicleType,
            (float) $request->input('pickup_latitude'),
            (float) $request->input('pickup_longitude'),
            (float) $request->input('destination_latitude'),
            (float) $request->input('destination_longitude'),
            (bool) $request->input('is_female', false),
        );

        if ($quote['distance_km'] > (float) config('routing.max_local_trip_km', 80)) {
            return response()->json(['success' => false, 'message' => 'Pickup and destination are too far apart for a local trip'], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'fare' => $quote['fare']['total_fare'],
                'distance_km' => $quote['distance_km'],
                'duration_min' => $quote['duration_min'],
                // Which routing engine priced this, so the client can say "approximate" on a fallback
                'route_provider' => $quote['route_provider'],
                'approximate' => $quote['route_provider'] === 'straight_line',
                'breakdown' => $quote['fare'],
                'negotiation' => app(NegotiationService::class)->bounds((float) $quote['fare']['total_fare']) + ['suggested' => $quote['fare']['total_fare']],
            ],
        ]);
    }

    /** One call for the ride-type cards: fare, pickup ETA and driver count for every active vehicle type. */
    public function estimateAll(Request $request): JsonResponse
    {
        $request->validate([
            'pickup_latitude' => 'required|numeric|between:-90,90',
            'pickup_longitude' => 'required|numeric|between:-180,180',
            'destination_latitude' => 'required|numeric|between:-90,90',
            'destination_longitude' => 'required|numeric|between:-180,180',
            'is_female' => 'nullable|boolean',
        ]);
        $pLat = (float) $request->input('pickup_latitude');
        $pLng = (float) $request->input('pickup_longitude');
        $dLat = (float) $request->input('destination_latitude');
        $dLng = (float) $request->input('destination_longitude');

        $areas = app(ServiceAreaService::class);
        foreach ([['Pickup', $pLat, $pLng], ['Destination', $dLat, $dLng]] as [$label, $lat, $lng]) {
            if (! $areas->contains($lat, $lng)) {
                return response()->json(['success' => false, 'error_code' => 'OUTSIDE_SERVICE_AREA', 'message' => "{$label} is outside our service area (Cairo and Giza)."], 422);
            }
        }

        $quotes = app(FareQuoteService::class);
        $eta = app(EtaService::class);
        $neg = app(NegotiationService::class);
        $types = [];
        $tooFar = false;
        foreach (VehicleType::where('is_active', true)->orderBy('id')->get() as $vt) {
            $q = $quotes->quote($vt, $pLat, $pLng, $dLat, $dLng, (bool) $request->input('is_female', false));
            if ($q['distance_km'] > (float) config('routing.max_local_trip_km', 80)) {
                $tooFar = true;
                break;
            }
            $near = $eta->nearestFor($pLat, $pLng, $vt->id);
            $types[] = [
                'vehicle_type_id' => $vt->id,
                'name' => $vt->name,
                'slug' => $vt->slug,
                'seating_capacity' => $vt->seating_capacity,
                'fare' => $q['fare']['total_fare'],
                'distance_km' => $q['distance_km'],
                'duration_min' => $q['duration_min'],
                'route_provider' => $q['route_provider'],
                'approximate' => $q['route_provider'] === 'straight_line',
                'surge_multiplier' => $q['surge_multiplier'],
                'eta_min' => $near['eta_min'],
                'nearby_drivers' => $near['nearby_count'],
                'negotiation' => $neg->bounds((float) $q['fare']['total_fare']),
            ];
        }
        if ($tooFar) {
            return response()->json(['success' => false, 'message' => 'Pickup and destination are too far apart for a local trip'], 422);
        }

        return response()->json(['success' => true, 'data' => ['vehicle_types' => $types]]);
    }

    /** Anonymous nearby cars for the rider's map. No ids, names or plates. */
    public function nearbyDrivers(Request $request): JsonResponse
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'vehicle_type_id' => 'nullable|exists:vehicle_types,id',
        ]);
        $lat = (float) $request->input('latitude');
        $lng = (float) $request->input('longitude');
        $radius = (float) config('dispatch.eta_radius_km', 10);

        // Hex-ring search first, the radius search stays as the fallback
        $drivers = $request->filled('vehicle_type_id')
            ? app(DriverRepository::class)->findEligibleForRide($lat, $lng, (int) $request->input('vehicle_type_id'))
            : (app(HexDispatchService::class)->nearest($lat, $lng)
                ?? app(DriverRepository::class)->findNearby($lat, $lng, $radius));

        $cars = $drivers->filter(fn ($d) => $d->latitude !== null)->take(20)->map(fn ($d) => [
            'lat' => round((float) $d->latitude, 4), 'lng' => round((float) $d->longitude, 4),
        ])->values();

        return response()->json(['success' => true, 'data' => $cars]);
    }

    /** Digital receipt for a finished trip. Rider only. Shows what was charged, not the captain's commission. */
    public function receipt(int $id, Request $request): JsonResponse
    {
        $ride = Ride::with('driver.user', 'vehicle', 'vehicleType')->where('id', $id)->where('rider_id', $request->user()->id)->first();
        if (! $ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }
        if (! in_array($ride->status, [RideStatus::RideCompleted, RideStatus::Completed], true)) {
            return response()->json(['success' => false, 'message' => 'The receipt is available after the trip ends'], 422);
        }
        $payment = Payment::where('ride_id', $ride->id)->first();
        $snap = $ride->pricing_snapshot ?? [];

        return response()->json(['success' => true, 'data' => [
            'receipt_no' => $ride->booking_id,
            'date' => $ride->completed_at?->toIso8601String(),
            'pickup' => $ride->pickup_address,
            'destination' => $ride->destination_address,
            'distance_km' => $ride->actual_distance !== null ? (float) $ride->actual_distance : null,
            'duration_min' => $ride->actual_duration,
            'vehicle_type' => $ride->vehicleType?->name,
            'driver' => $ride->driver?->user?->name,
            'plate' => $ride->vehicle?->license_plate,
            'currency' => $payment->currency ?? 'EGP',
            'total' => $payment ? (float) $payment->amount : (float) $ride->agreed_fare,
            'quoted_fare' => $ride->agreed_fare !== null ? (float) $ride->agreed_fare : null,
            'fare_breakdown' => $snap['breakdown'] ?? null,
            'payment_method' => $ride->payment_method,
            'instapay_number' => $ride->payment_method === 'instapay' ? $ride->driver?->payout_phone : null,
            'instapay_status' => $ride->payment_method === 'instapay' ? InstapayConfirmation::where('ride_id', $ride->id)->value('status') : null,
        ]]);
    }

    public function cancel(int $id, CancelRideRequest $request): JsonResponse
    {
        try {
            $penaltyApplied = false;
            $penaltyAmount = 0.0;

            $ride = DB::transaction(function () use ($id, $request, &$penaltyApplied, &$penaltyAmount) {
                $lockedRide = Ride::where('id', $id)->lockForUpdate()->first();
                if (! $lockedRide) {
                    throw new \RuntimeException('Ride not found', 404);
                }
                if ($lockedRide->rider_id !== $request->user()->id) {
                    throw new \RuntimeException('Unauthorized', 403);
                }

                // If already cancelled, do nothing and return safely (idempotent)
                if ($lockedRide->status === RideStatus::Cancelled) {
                    return $lockedRide;
                }

                // Completed or started rides cannot be cancelled
                if (in_array($lockedRide->status, [RideStatus::RideCompleted, RideStatus::Completed, RideStatus::RideStarted])) {
                    throw new \RuntimeException('Cannot cancel a started or completed ride', 422);
                }

                $reasonId = $request->input('cancellation_reason_id');
                $reasonText = $request->input('cancellation_reason');
                $comment = $request->input('cancellation_comment');

                // Penalty: if driver is assigned and within 150m of pickup, apply penalty
                if ($lockedRide->driver_id && $lockedRide->driver) {
                    $driverLat = $lockedRide->driver->latitude;
                    $driverLng = $lockedRide->driver->longitude;

                    if ($driverLat && $driverLng) {
                        $distanceToPickup = $this->calculateDistance(
                            (float) $driverLat,
                            (float) $driverLng,
                            (float) $lockedRide->pickup_latitude,
                            (float) $lockedRide->pickup_longitude
                        );

                        if ($distanceToPickup <= 0.15) {
                            // Apply cancellation penalty
                            $penaltyAmount = $lockedRide->vehicleType?->cancellation_fee ?? 5.00;
                            Log::info('Rider cancellation penalty triggered', [
                                'ride_id' => $lockedRide->id,
                                'distance_km' => $distanceToPickup,
                                'penalty' => $penaltyAmount,
                            ]);

                            // Record penalty via wallet/ledger
                            if (! config('payments.wallet_enabled')) {
                                // Cash and InstaPay launch: no wallet to charge. Record the fee as owed, never trap the rider in the ride.
                                RiderPenalty::create([
                                    'rider_id' => $request->user()->id, 'ride_id' => $lockedRide->id,
                                    'amount' => $penaltyAmount, 'reason' => 'Late cancellation, captain at pickup',
                                ]);
                                $penaltyApplied = true;
                                Notification::create([
                                    'type' => 'cancellation_fee', 'notifiable_type' => User::class, 'notifiable_id' => $request->user()->id,
                                    'data' => ['ride_id' => $lockedRide->id, 'amount' => $penaltyAmount, 'message' => "A cancellation fee of {$penaltyAmount} EGP is owed for ride #{$lockedRide->booking_id}."],
                                ]);
                                goto cancel_now;
                            }
                            $wallet = Wallet::where('user_id', $request->user()->id)->lockForUpdate()->first();
                            if (! $wallet || $wallet->balance < $penaltyAmount) {
                                throw new \RuntimeException('Insufficient wallet balance to cover the cancellation fee.', 422);
                            }

                            $balanceBefore = (float) $wallet->balance;
                            $wallet->balance = $balanceBefore - $penaltyAmount;
                            $wallet->save();
                            $balanceAfter = (float) $wallet->balance;

                            LedgerEntry::create([
                                'user_id' => $request->user()->id,
                                'type' => 'debit',
                                'amount' => $penaltyAmount,
                                'balance_before' => $balanceBefore,
                                'balance_after' => $balanceAfter,
                                'description' => 'Cancellation penalty — ride #'.$lockedRide->booking_id,
                            ]);

                            AuditLogService::log(
                                'wallet_debit',
                                $request->user()->id,
                                null,
                                Wallet::class,
                                $wallet->id,
                                $penaltyAmount,
                                ['ride_id' => $lockedRide->id, 'description' => 'Cancellation penalty — ride #'.$lockedRide->booking_id]
                            );

                            $penaltyApplied = true;

                            Notification::create([
                                'type' => 'wallet_debit',
                                'notifiable_type' => User::class,
                                'notifiable_id' => $request->user()->id,
                                'data' => [
                                    'ride_id' => $lockedRide->id,
                                    'amount' => $penaltyAmount,
                                    'message' => "Cancellation penalty of {$penaltyAmount} applied for ride #{$lockedRide->booking_id}.",
                                ],
                            ]);
                        }
                    } else {
                        Log::info('Cannot calculate cancellation penalty — driver location unknown', [
                            'ride_id' => $lockedRide->id,
                        ]);
                    }
                }

                cancel_now:
                $updatedRide = $this->rideService->cancelRide(
                    $id,
                    $reasonText,
                    'rider',
                    $reasonId,
                    $comment
                );

                return $updatedRide;
            });

            $responseData = new RideResource($ride->fresh()->load('driver.user', 'vehicleType'));

            Realtime::emit(new RideCancelled($ride));

            return response()->json([
                'success' => true,
                'message' => 'Ride cancelled'.($penaltyApplied ? ' — penalty applied' : ''),
                'data' => $responseData,
                'penalty' => $penaltyApplied ? [
                    'applied' => true,
                    'amount' => $penaltyAmount,
                ] : null,
            ]);
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            if ($code < 400 || $code >= 600) {
                $code = 400;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
        }
    }

    public function trackDriver(Request $request, int $driverId): JsonResponse
    {
        // A rider may only see a captain who is on one of their own live rides
        $assigned = Ride::where('driver_id', $driverId)
            ->where('rider_id', $request->user()->id)
            ->whereIn('status', ['driver_assigned', 'driver_arrived', 'ride_started'])
            ->exists();
        if (! $assigned) {
            return response()->json(['success' => false, 'message' => 'Forbidden', 'code' => 'FORBIDDEN'], 403);
        }

        $driver = Driver::find($driverId);

        if (! $driver || ! $driver->is_online) {
            return response()->json([
                'success' => true,
                'data' => null,
            ]);
        }

        $pos = app(DriverLocationService::class)->position($driver->id);

        return response()->json([
            'success' => true,
            'data' => [
                'latitude' => $pos['lat'] ?? null,
                'longitude' => $pos['lng'] ?? null,
                'bearing' => $pos['heading'] ?? 0,
            ],
        ]);
    }

    /**
     * Women's mode: she answers whether a male captain is acceptable. Until she says yes,
     * no male captain is offered the ride or allowed to take it.
     */
    public function genderConsent(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate(['allow' => 'required|boolean']);

        $ride = Ride::where('id', $id)->where('rider_id', $request->user()->id)->first();
        if (! $ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        if (! $ride->women_mode) {
            return response()->json([
                'success' => false,
                'error_code' => 'NOT_WOMENS_MODE',
                'message' => "This ride is not in women's mode.",
            ], 422);
        }

        if ($ride->status !== RideStatus::SearchingDriver) {
            return response()->json([
                'success' => false,
                'error_code' => 'RIDE_NOT_SEARCHING',
                'message' => 'This ride is no longer looking for a captain.',
            ], 409);
        }

        if ($validated['allow']) {
            $ride->update([
                'male_captain_consent' => true,
                'gender_match_state' => 'consented',
                'consent_requested_at' => null,
            ]);
            app(RideService::class)->dispatchRide($ride);
            $message = 'Any captain can take this ride now.';
        } else {
            $ride->update([
                'gender_match_state' => 'searching_female',
                'consent_requested_at' => null,
            ]);
            $message = 'We will keep looking for a female captain. You can cancel at any time.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => new RideResource($ride->fresh()),
        ]);
    }

    /** A promo code the rider typed: what it is worth on this fare, before they book. */
    public function validatePromo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:40',
            'fare' => 'nullable|numeric|min:0',
        ]);

        return response()->json([
            'success' => true,
            'data' => app(PromoService::class)->quote($data['code'], (float) ($data['fare'] ?? 0)),
        ]);
    }

    /** Child ride: the guardian answers a stop the captain asked for. */
    public function stopDecision(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate(['approve' => 'required|boolean']);

        $ride = Ride::where('id', $id)->where('rider_id', $request->user()->id)->first();
        if (! $ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        try {
            $ride = app(ChildRideService::class)->decideStop($ride, (bool) $validated['approve']);
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            if ($code < 100 || $code >= 600) {
                $code = 400;
            }

            return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
        }

        return response()->json([
            'success' => true,
            'message' => $validated['approve'] ? 'Stop allowed' : 'Stop refused',
            'data' => new RideResource($ride->load('driver.user')),
        ]);
    }

    /** Whether women's mode can be offered here right now, so the app can warn before she books. */
    public function womenModeAvailability(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'vehicle_type_id' => 'required|exists:vehicle_types,id',
        ]);

        $enabled = (bool) config('women_mode.enabled', true);
        $count = $enabled
            ? app(DriverRepository::class)->findEligibleForRide(
                (float) $data['latitude'],
                (float) $data['longitude'],
                (int) $data['vehicle_type_id'],
                null,
                false,
                true,
            )->count()
            : 0;

        return response()->json(['success' => true, 'data' => [
            'enabled' => $enabled,
            'female_captains_available' => $count,
            'consent_after_seconds' => (int) config('women_mode.consent_after_seconds', 45),
        ]]);
    }

    public function acceptAnyDriver(int $id, Request $request): JsonResponse
    {
        $updated = Ride::where('id', $id)->where('rider_id', $request->user()->id)
            ->update(['fallback_to_any_driver_accepted' => true]);
        if (! $updated) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Fallback enabled',
        ]);
    }

    public function recentCompletedPendingRating(Request $request): JsonResponse
    {
        $user = $request->user();
        $isRider = $user->rider()->exists();

        if ($isRider) {
            $ride = Ride::with('driver.user', 'driver.vehicles.vehicleType', 'vehicle.vehicleType', 'vehicleType', 'vehicle')
                ->where('rider_id', $user->id)
                ->whereIn('status', ['ride_completed', 'completed'])
                ->where('rating_by_rider', false)
                ->whereNull('rider_completed_dismissed_at')
                ->whereNotNull('driver_id')
                ->orderBy('completed_at', 'desc')
                ->first();
        } else {
            $driver = $user->driver;
            if (! $driver) {
                return response()->json(['success' => true, 'data' => null]);
            }
            $ride = Ride::with('rider', 'vehicle.vehicleType', 'vehicleType')
                ->where('driver_id', $driver->id)
                ->whereIn('status', ['ride_completed', 'completed'])
                ->where('rating_by_driver', false)
                ->whereNull('driver_completed_dismissed_at')
                ->whereNotNull('rider_id')
                ->orderBy('completed_at', 'desc')
                ->first();
        }

        return response()->json([
            'success' => true,
            'data' => $ride ? new RideResource($ride) : null,
        ]);
    }

    public function dismissCompleted(int $id, Request $request): JsonResponse
    {
        $ride = Ride::find($id);
        if (! $ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        if (! in_array($ride->status->value, ['ride_completed', 'completed'])) {
            return response()->json(['success' => false, 'message' => 'Ride is not completed'], 422);
        }

        $user = $request->user();
        $isRider = $ride->rider_id === $user->id;
        $isDriver = $ride->driver_id && $ride->driver?->user_id === $user->id;

        if ($isRider) {
            $ride->update(['rider_completed_dismissed_at' => now()]);
        } elseif ($isDriver) {
            $ride->update(['driver_completed_dismissed_at' => now()]);
        } else {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Ride dismissed',
            'data' => new RideResource($ride->fresh()),
        ]);
    }

    private function calculateDistance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($earthRadius * $c, 2);
    }
}
