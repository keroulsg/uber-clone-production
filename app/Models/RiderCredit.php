<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money the platform owes a rider, earned from a cancellation fee split. Spent on a later ride.
 */
class RiderCredit extends Model
{
    protected $fillable = [
        'user_id',
        'amount',
        'source',
        'source_id',
        'note',
        'expires_at',
        'used_at',
        'used_ride_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Spend credit on a ride, oldest first. Returns the piastres actually used (never more than
     * what was available or than the fare). Each row records the ride it was spent on.
     */
    public static function spend(int $userId, int $piastres, int $rideId): int
    {
        if ($piastres <= 0) {
            return 0;
        }

        $rows = static::where('user_id', $userId)->whereNull('used_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('id')->lockForUpdate()->get();

        $left = $piastres;
        foreach ($rows as $row) {
            if ($left <= 0) {
                break;
            }
            $rowPi = (int) round(((float) $row->amount) * 100);
            if ($rowPi <= $left) {
                $row->update(['used_at' => now(), 'used_ride_id' => $rideId]);
                $left -= $rowPi;
            }
        }

        return $piastres - $left;
    }

    /** Unspent, unexpired credit for a rider, in piastres so the arithmetic stays exact. */
    public static function availablePiastres(int $userId): int
    {
        $rows = static::where('user_id', $userId)->whereNull('used_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get(['amount']);

        return (int) round($rows->sum(fn ($row) => (float) $row->amount) * 100);
    }
}
