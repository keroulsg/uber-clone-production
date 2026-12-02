<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RiderPenalty extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'settled_at' => 'datetime'];
    }
}
