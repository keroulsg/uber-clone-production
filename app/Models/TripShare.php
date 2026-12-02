<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TripShare extends Model
{
    protected $fillable = ['ride_id', 'user_id', 'token', 'expires_at', 'revoked_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function ride()
    {
        return $this->belongsTo(Ride::class);
    }

    public function isLive(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
