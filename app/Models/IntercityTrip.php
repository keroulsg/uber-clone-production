<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntercityTrip extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['departs_at' => 'datetime', 'price_per_seat' => 'decimal:2', 'parcel_price' => 'decimal:2'];
    }

    public function route()
    {
        return $this->belongsTo(IntercityRoute::class, 'intercity_route_id');
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function bookings()
    {
        return $this->hasMany(IntercityBooking::class);
    }
}
