<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecurringRide extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['weekdays' => 'array', 'is_active' => 'boolean', 'starts_on' => 'date', 'ends_on' => 'date'];
    }

    public function rides()
    {
        return $this->hasMany(Ride::class);
    }
}
