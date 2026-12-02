<?php

namespace App\Http\Controllers\Api\Ride;

use App\Http\Controllers\Controller;
use App\Http\Resources\RideResource;
use App\Models\Ride;
use App\Models\RideBid;
use App\Services\NegotiationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rider side of price negotiation: see bids, pick one, or turn one down. */
class RideBidController extends Controller
{
    public function __construct(private NegotiationService $negotiation) {}

    public function index(int $id, Request $request): JsonResponse
    {
        $ride = Ride::where('id', $id)->where('rider_id', $request->user()->id)->first();
        if (! $ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        $bids = RideBid::with('driver.user', 'driver.vehicles')->where('ride_id', $ride->id)->where('status', 'pending')->orderBy('amount')->get()
            ->map(fn (RideBid $b) => [
                'id' => $b->id,
                'amount' => (float) $b->amount,
                'kind' => $b->kind,
                'created_at' => $b->created_at?->toISOString(),
                'driver' => [
                    'id' => $b->driver_id,
                    'name' => $b->driver?->user?->name,
                    'rating' => (float) ($b->driver?->average_rating ?? 0),
                    'latitude' => $b->driver?->latitude !== null ? (float) $b->driver->latitude : null,
                    'longitude' => $b->driver?->longitude !== null ? (float) $b->driver->longitude : null,
                ],
            ]);

        return response()->json([
            'success' => true,
            'data' => ['offered_fare' => (float) $ride->offered_fare, 'status' => $ride->status->value, 'bids' => $bids],
        ]);
    }

    public function select(int $id, int $bidId, Request $request): JsonResponse
    {
        try {
            $ride = $this->negotiation->select($id, $bidId, $request->user()->id);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return response()->json([
            'success' => true,
            'message' => 'Driver selected',
            'data' => new RideResource($ride->load('rider', 'vehicleType', 'driver.user', 'vehicle')),
        ]);
    }

    public function reject(int $id, int $bidId, Request $request): JsonResponse
    {
        try {
            $this->negotiation->reject($id, $bidId, $request->user()->id);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return response()->json(['success' => true, 'message' => 'Bid rejected']);
    }

    private function fail(\RuntimeException $e): JsonResponse
    {
        $code = $e->getCode();
        if ($code < 100 || $code >= 600) {
            $code = 400;
        }

        return response()->json(['success' => false, 'message' => $e->getMessage()], $code);
    }
}
