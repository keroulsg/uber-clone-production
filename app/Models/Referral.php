<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Referral extends Model
{
    protected $fillable = ['referrer_id', 'referred_id', 'status', 'qualified_ride_id', 'reward_amount', 'qualified_at', 'rewarded_at', 'rewarded_by'];

    protected function casts(): array
    {
        return ['qualified_at' => 'datetime', 'rewarded_at' => 'datetime'];
    }

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referred()
    {
        return $this->belongsTo(User::class, 'referred_id');
    }
}
