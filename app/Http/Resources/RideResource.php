<?php

namespace App\Http\Resources;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Services\EtaService;
use App\Services\Loyalty\LoyaltyService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RideResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'bookingId' => $this->booking_id ?? 'RIDE-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT),
            'rider' => new UserBriefResource($this->whenLoaded('rider')),
            'driver' => new DriverBriefResource($this->whenLoaded('driver')),
            'vehicle' => new VehicleBriefResource($this->whenLoaded('vehicle')),
            'vehicleType' => new VehicleTypeResource($this->whenLoaded('vehicleType')),
            'pickup' => [
                'address' => $this->pickup_address,
                'lat' => (float) $this->pickup_latitude,
                'lng' => (float) $this->pickup_longitude,
            ],
            'destination' => [
                'address' => $this->destination_address,
                'lat' => (float) $this->destination_latitude,
                'lng' => (float) $this->destination_longitude,
            ],
            'status' => $this->status->value,
            'estimatedDistance' => $this->estimated_distance ? (float) $this->estimated_distance : null,
            'estimatedDuration' => $this->estimated_duration,
            'estimatedFare' => (float) ($this->estimated_fare ?? 0),
            'agreedFare' => $this->agreed_fare !== null ? (float) $this->agreed_fare : null,
            'offeredFare' => $this->offered_fare !== null ? (float) $this->offered_fare : null,
            'driverEtaMin' => $this->when(
                $this->relationLoaded('driver') && $this->driver && $this->driver->latitude !== null
                    && in_array($this->status, [RideStatus::DriverAssigned], true),
                fn () => app(EtaService::class)->minutes((float) $this->driver->latitude, (float) $this->driver->longitude, (float) $this->pickup_latitude, (float) $this->pickup_longitude)['min']
            ),
            'scheduledAt' => $this->scheduled_at?->toIso8601String(),
            'tripType' => $this->trip_type ?? 'local',
            'intercityRouteId' => $this->intercity_route_id,
            'fareMode' => $this->fare_mode ?? 'fixed',
            'actualDistance' => $this->actual_distance ? (float) $this->actual_distance : null,
            'actualDuration' => $this->actual_duration,
            'actualFare' => $this->actual_fare ? (float) $this->actual_fare : null,
            'surgeMultiplier' => $this->surge_multiplier ? (float) $this->surge_multiplier : null,
            'paymentMethod' => $this->payment_method,
            'paymentStatus' => $this->payment_status,
            // Rider pays the captain directly. Shown only for InstaPay trips once a captain is assigned.
            'instapayNumber' => $this->when(
                $this->payment_method === 'instapay' && $this->driver_id,
                fn () => $this->relationLoaded('driver') ? $this->driver?->payout_phone : Driver::where('id', $this->driver_id)->value('payout_phone')
            ),
            // Everything the rider needs to pay: where, how much, and a ready-to-copy number
            'instapay' => $this->when(
                $this->payment_method === 'instapay' && $this->driver_id,
                fn () => [
                    'number' => $this->relationLoaded('driver') ? $this->driver?->payout_phone : Driver::where('id', $this->driver_id)->value('payout_phone'),
                    'accountName' => $this->relationLoaded('driver') ? $this->driver?->payout_account_name : Driver::where('id', $this->driver_id)->value('payout_account_name'),
                    'amount' => max(0, (float) ($this->actual_fare ?? $this->agreed_fare ?? 0) - LoyaltyService::discountFor($this->resource)),
                    'currency' => 'EGP',
                ]
            ),
            'loyalty' => $this->when(
                (float) $this->loyalty_discount_pct > 0,
                fn () => ['discount' => LoyaltyService::discountFor($this->resource), 'discountPct' => (float) $this->loyalty_discount_pct]
            ),
            'routePolyline' => $this->route_polyline,
            'createdAt' => $this->created_at?->toISOString(),
            'pickedUpAt' => $this->picked_up_at?->toISOString(),
            'droppedAt' => $this->dropped_at?->toISOString(),
            'completedAt' => $this->completed_at?->toISOString(),
            'cancelledAt' => $this->cancelled_at?->toISOString(),
            'cancelledBy' => $this->cancelled_by,
            'cancellationReason' => $this->cancellation_reason,
            'cancellationReasonId' => $this->cancellation_reason_id ? (string) $this->cancellation_reason_id : null,
            'cancellationComment' => $this->cancellation_comment,
            'femaleDriverPreferred' => $this->female_driver_preferred,
            'femaleDriverUnavailable' => $this->female_driver_unavailable,
            'fallbackAvailable' => $this->fallback_available,
            'fallbackToAnyDriverAccepted' => $this->fallback_to_any_driver_accepted,
            'driverRated' => $this->rating_by_driver,
            'riderRated' => $this->rating_by_rider,
        ];
    }
}
