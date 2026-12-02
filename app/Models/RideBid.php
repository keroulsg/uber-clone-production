<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RideBid extends Model
{
    protected $fillable = ['ride_id', 'driver_id', 'amount', 'kind', 'status'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function ride()
    {
        return $this->belongsTo(Ride::class);
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }
}
