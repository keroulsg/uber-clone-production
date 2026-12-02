<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstapayConfirmation extends Model
{
    protected $fillable = [
        'ride_id', 'rider_id', 'driver_id', 'amount', 'payee_number', 'status', 'rider_paid_at', 'reference',
        'proof_path', 'proof_hash', 'captain_confirmed_at', 'disputed_by', 'dispute_reason', 'disputed_at',
        'resolved_by', 'resolved_at', 'resolution_note',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'rider_paid_at' => 'datetime', 'captain_confirmed_at' => 'datetime',
            'disputed_at' => 'datetime', 'resolved_at' => 'datetime',
        ];
    }

    public function ride(): BelongsTo
    {
        return $this->belongsTo(Ride::class);
    }
}
