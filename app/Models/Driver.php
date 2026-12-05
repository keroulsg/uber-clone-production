<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Driver extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'license_expires_at',
        'vehicle_registration_expires_at',
        'insurance_expires_at',
        'license_number',
        'is_online',
        'accepts_intercity',
        'is_approved',
        'is_verified',
        'is_active',
        'status',
        'average_rating',
        'total_rides',
        'total_earnings',
        'current_balance',
        'acceptance_rate',
        'completion_rate',
        'payout_method',
        'payout_phone',
        'payout_account_name',
        'profile_photo_url',
        'license_front_image',
        'license_back_image',
        'identity_front_image',
        'identity_back_image',
        'criminal_record',
        'verification_document',
        'address',
        'city',
        'state',
        'latitude',
        'longitude',
        'gender',
        'female_only',
        'women_mode_approved_at',
        'women_mode_approved_by',
        'has_child_seat',
        'child_seat_type',
        'selfie_path',
        'selfie_status',
        'selfie_submitted_at',
        'selfie_reviewed_at',
        'selfie_reviewed_by',
        'selfie_rejection_reason',
        'selfie_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'is_online' => 'boolean',
            'license_expires_at' => 'date',
            'vehicle_registration_expires_at' => 'date',
            'insurance_expires_at' => 'date',
            'expiry_notices' => 'array',
            'accepts_intercity' => 'boolean',
            'is_approved' => 'boolean',
            'is_verified' => 'boolean',
            'is_active' => 'boolean',
            'average_rating' => 'decimal:2',
            'total_rides' => 'integer',
            'total_earnings' => 'decimal:2',
            'current_balance' => 'decimal:2',
            'acceptance_rate' => 'decimal:2',
            'completion_rate' => 'decimal:2',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'female_only' => 'boolean',
            'women_mode_approved_at' => 'datetime',
            'has_child_seat' => 'boolean',
            'selfie_submitted_at' => 'datetime',
            'selfie_reviewed_at' => 'datetime',
            'selfie_expires_at' => 'datetime',
            'verification_document' => 'array',
        ];
    }

    /** The uploaded document set and its review state, as an array even when the column is empty. */
    public function documentReview(): array
    {
        /** @var array<string, mixed>|null $documents */
        $documents = $this->verification_document;

        return $documents ?? [];
    }

    /**
     * Approved for women's mode: a female captain whose identity an admin checked.
     * `female_only` alone is not enough, so a captain can never opt herself in.
     */
    public function servesWomenMode(): bool
    {
        return (bool) $this->female_only && $this->women_mode_approved_at !== null;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function vehicles()
    {
        return $this->hasMany(Vehicle::class);
    }

    public function rides()
    {
        return $this->hasMany(Ride::class);
    }

    public function debts()
    {
        return $this->hasMany(DriverDebt::class);
    }

    public function warnings()
    {
        return $this->hasMany(DriverWarning::class);
    }

    public function penalties()
    {
        return $this->hasMany(DriverPenalty::class);
    }

    public function scopeOnline($query)
    {
        return $query->where('is_online', true)->where('is_active', true);
    }
}
