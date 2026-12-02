<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BonusRule extends Model
{
    protected $fillable = ['name', 'name_ar', 'period', 'target_trips', 'reward_amount', 'peak_start', 'peak_end', 'streak_days', 'min_rating', 'min_acceptance_rate', 'is_active', 'starts_at', 'ends_at'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'reward_amount' => 'decimal:2', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }
}
