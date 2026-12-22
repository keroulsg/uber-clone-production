<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

class DriverResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'userId' => (string) $this->user_id,
            'user' => new UserResource($this->whenLoaded('user')),
            'email' => $this->whenLoaded('user', fn () => $this->user->email),
            'licenseNumber' => $this->license_number,
            'gender' => $this->gender,
            'femaleOnly' => (bool) $this->female_only,
            'womenMode' => [
                'approved' => $this->women_mode_approved_at !== null,
                'approvedAt' => $this->women_mode_approved_at?->toIso8601String(),
                'hasChildSeat' => (bool) $this->has_child_seat,
                'childSeatType' => $this->child_seat_type,
            ],
            'isOnline' => $this->is_online,
            'accepts_intercity' => (bool) $this->accepts_intercity,
            'acceptsIntercity' => (bool) $this->accepts_intercity,
            'isApproved' => $this->is_approved,
            'isVerified' => $this->is_verified,
            'status' => $this->status,
            'averageRating' => (float) $this->average_rating,
            'totalRides' => $this->total_rides,
            'totalEarnings' => (float) $this->total_earnings,
            'currentBalance' => (float) $this->current_balance,
            'acceptanceRate' => (float) $this->acceptance_rate,
            'completionRate' => (float) $this->completion_rate,
            'vehicle' => $this->whenLoaded('vehicles', fn () => new VehicleResource($this->vehicles->first())),
            'profilePhotoUrl' => $this->profile_photo_url,
            'licenseFrontImage' => $this->license_front_image ? URL::temporarySignedRoute('driver.document', now()->addMinutes(5), ['driverId' => $this->id, 'type' => 'license_front']) : null,
            'licenseBackImage' => $this->license_back_image ? URL::temporarySignedRoute('driver.document', now()->addMinutes(5), ['driverId' => $this->id, 'type' => 'license_back']) : null,
            'identityFrontImage' => $this->identity_front_image ? URL::temporarySignedRoute('driver.document', now()->addMinutes(5), ['driverId' => $this->id, 'type' => 'identity_front']) : null,
            'identityBackImage' => $this->identity_back_image ? URL::temporarySignedRoute('driver.document', now()->addMinutes(5), ['driverId' => $this->id, 'type' => 'identity_back']) : null,
            'criminalRecord' => $this->criminal_record ? URL::temporarySignedRoute('driver.document', now()->addMinutes(5), ['driverId' => $this->id, 'type' => 'criminal_record']) : null,
            'verificationDocument' => $this->verification_document,
            'address' => $this->address,
            'city' => $this->city,
            'state' => $this->state,
            'latitude' => $this->latitude ? (float) $this->latitude : null,
            'longitude' => $this->longitude ? (float) $this->longitude : null,
            'createdAt' => $this->created_at?->toISOString(),
            // When his weekly settlement is due and whether he is late. Read only.
            'settlement' => $this->when(
                $this->resource instanceof \App\Models\Driver,
                fn () => app(\App\Services\SettlementSchedule::class)->statusFromAmount(
                    $this->relationLoaded('debts')
                        ? (float) $this->debts->whereNull('paid_at')->sum('amount')
                        : app(\App\Services\DriverDebtService::class)->getTotalOutstanding((int) $this->id)
                )
            ),
        ];
    }
}
