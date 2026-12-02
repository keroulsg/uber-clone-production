<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only, like every money record. */
class JournalLine extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Journal lines are immutable.'));
        static::deleting(fn () => throw new \LogicException('Journal lines cannot be deleted.'));
    }

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, "journal_entry_id");
    }
}
