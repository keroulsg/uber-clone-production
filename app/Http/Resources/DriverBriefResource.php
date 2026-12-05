<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DriverBriefResource extends JsonResource
{
    /** Gender is only shown where the ride needs it (women's mode, family rides). */
    public bool $showGender = true;

    public function hideGender(bool $hide = true): static
    {
        $this->showGender = ! $hide;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'user' => new UserBriefResource($this->whenLoaded('user')),
            'gender' => $this->showGender ? $this->gender : null,
            'femaleOnly' => (bool) $this->female_only,
            'womenModeVerified' => $this->women_mode_approved_at !== null,
            'averageRating' => (float) $this->average_rating,
            'totalRides' => $this->total_rides,
            'profilePhotoUrl' => $this->profile_photo_url,
            'vehicle' => $this->whenLoaded('vehicles', fn () => new VehicleBriefResource($this->vehicles->first())),
        ];
    }
}
