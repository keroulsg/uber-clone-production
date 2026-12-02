<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only, like every money record. */
class JournalEntry extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Journal entries are immutable.'));
        static::deleting(fn () => throw new \LogicException('Journal entries cannot be deleted.'));
    }

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }
}
