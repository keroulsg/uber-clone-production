<?php

namespace App\Http\Resources;

use App\Enums\RideStatus;
use App\Models\Driver;
use App\Services\ChildRideService;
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
            'driver' => $this->whenLoaded('driver', fn () => (new DriverBriefResource($this->driver))->hideGender(
                (bool) config('women_mode.hide_captain_gender', false) && ! $this->women_mode && ! $this->with_children
            )),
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
            // The coupon the rider typed, and what it took off the fare, so the app can say what was saved
            // and the admin can see which code paid for a ride.
            'promoCode' => $this->promo_code,
            'promoDiscount' => $this->promo_discount !== null ? (float) $this->promo_discount : null,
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
            'womenMode' => [
                'enabled' => (bool) $this->women_mode,
                'state' => $this->gender_match_state,
                'awaitingConsent' => $this->gender_match_state === 'awaiting_consent',
                'consentRequestedAt' => $this->consent_requested_at?->toISOString(),
                'maleCaptainConsent' => (bool) $this->male_captain_consent,
            ],
            'family' => [
                'withChildren' => (bool) $this->with_children,
                'childCount' => $this->child_count,
                'childSeatRequired' => (bool) $this->child_seat_required,
            ],
            // A child travelling alone: the codes and the live link are only for the guardian, never the captain
            'childRide' => $this->when((bool) $this->unaccompanied_child, function () use ($request) {
                $isGuardian = $request->user() !== null && (int) $request->user()->id === (int) $this->rider_id;
                $payload = app(ChildRideService::class)->guardianPayload($this->resource);

                if (! $isGuardian) {
                    $payload['pickupCode'] = null;
                    $payload['dropoffCode'] = null;
                    $payload['tripShareUrl'] = null;
                    $payload['captainPhone'] = null;
                }

                return $payload;
            }),
            'femaleDriverUnavailable' => $this->female_driver_unavailable,
            'fallbackAvailable' => $this->fallback_available,
            'fallbackToAnyDriverAccepted' => $this->fallback_to_any_driver_accepted,
            'driverRated' => $this->rating_by_driver,
            'riderRated' => $this->rating_by_rider,
        ];
    }
}
