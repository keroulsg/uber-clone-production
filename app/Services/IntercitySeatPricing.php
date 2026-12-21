<?php

namespace App\Services;

use App\Services\Settings\PlatformSettings;

/**
 * What one seat costs on a shared intercity trip.
 *
 * The rule, set by the owner: the whole-car fare is split across the seats the captain sells.
 * Two seats means half each, three means a third each, and so on. The captain collects the full
 * fare from his passengers; the platform never invents a price per seat.
 *
 * Money is handled in piastres (1 EGP = 100 piastres) so no fraction is lost: the per-seat price
 * is rounded UP to the piastre, which means the seats together never bring in less than the
 * quoted fare (they can bring at most seats-1 piastres more, never less).
 */
class IntercitySeatPricing
{
    public function maxSeats(): int
    {
        return max(1, min(8, PlatformSettings::int('intercity_max_seats_per_car')));
    }

    /** The fare split across the seats sold, in piastres. @return array{per_seat: float, piastres_per_seat: int, seats: int, total_piastres: int} */
    public function split(float $carFare, int $seats): array
    {
        $seats = max(1, $seats);
        $totalPiastres = (int) round(max(0.0, $carFare) * 100);
        $perSeat = (int) ceil($totalPiastres / $seats);

        return [
            'per_seat' => round($perSeat / 100, 2),
            'piastres_per_seat' => $perSeat,
            'seats' => $seats,
            'total_piastres' => $totalPiastres,
        ];
    }

    /** The seat price for a trip the captain is opening. @return array{price: float, error: string|null} */
    public function resolve(float $carFare, int $seats): array
    {
        if ($carFare <= 0) {
            return ['price' => 0.0, 'error' => 'The route has no fare yet, so a seat price cannot be worked out.'];
        }

        return ['price' => $this->split($carFare, $seats)['per_seat'], 'error' => null];
    }

    /**
     * What a seat costs when the car is sold out, for the route list before a captain opens a trip.
     */
    public function suggest(float $carFare): float
    {
        return $this->split($carFare, $this->maxSeats())['per_seat'];
    }
}
