<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use HasFactory;

    /** Cached lookup for hot paths (fare maths). Cleared whenever a setting is saved. */
    public static function cached(string $key, mixed $default = null): mixed
    {
        $all = \Illuminate\Support\Facades\Cache::remember('settings:all', 60, fn () => static::query()->pluck('value', 'key')->all());

        return $all[$key] ?? $default;
    }

    protected static function booted(): void
    {
        static::saved(fn () => \Illuminate\Support\Facades\Cache::forget('settings:all'));
        static::deleted(fn () => \Illuminate\Support\Facades\Cache::forget('settings:all'));
    }

    protected $fillable = [
        'key',
        'value',
        'group',
        'type',
        'description',
    ];
}
