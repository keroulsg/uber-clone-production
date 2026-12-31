<?php

namespace App\Http\Resources;

use App\Services\Loyalty\RankService;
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

    /**
     * The captain's rank as display text, or the first rung when none is earned yet:
     * a new captain is still a captain, and the apps show that name from day one.
     *
     * @return array{code: string, name: string, name_ar: string}
     */
    private function rankPayload(): array
    {
        try {
            $rank = app(RankService::class)->captainRank($this->resource);
        } catch (\Throwable $e) {
            $rank = null;
        }

        return [
            'code' => (string) ($rank['code'] ?? 'arabgy'),
            'name' => (string) ($rank['name'] ?? 'Arabgy'),
            'name_ar' => (string) ($rank['name_ar'] ?? 'عربجي'),
        ];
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
            // The captain is named by rank in the apps, never by the word 'captain'.
            // The name travels ready to show, so no client has to know the ladder.
            'rank' => $this->rankPayload(),
        ];
    }
}
