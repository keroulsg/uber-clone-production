<?php

namespace App\Models;

use App\Enums\PromoType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromoCode extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'type',
        'value',
        'min_ride_amount',
        'max_discount',
        'usage_limit',
        'used_count',
        'expires_at',
        'is_active',
        'created_by',
    ];

    /** The admin who created the code, if the code was created from the panel. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function casts(): array
    {
        return [
            'type' => PromoType::class,
            'value' => 'decimal:2',
            'min_ride_amount' => 'decimal:2',
            'max_discount' => 'decimal:2',
            'usage_limit' => 'integer',
            'used_count' => 'integer',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}
