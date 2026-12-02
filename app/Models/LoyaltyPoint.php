<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only. */
class LoyaltyPoint extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Loyalty points are immutable.'));
        static::deleting(fn () => throw new \LogicException('Loyalty points cannot be deleted.'));
    }
}
