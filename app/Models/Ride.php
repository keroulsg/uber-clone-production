<?php

namespace App\Models;

use App\Enums\RideStatus;
use App\Services\Loyalty\LoyaltyService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Ride extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (Ride $ride) {
            try {
                app(LoyaltyService::class)->snapshotDiscount($ride);
            } catch (\Throwable) {
                // a loyalty problem must never block booking
            }
        });
    }

    protected $fillable = [
        'booking_id',
        'rider_id',
        'driver_id',
        'vehicle_type_id',
        'vehicle_id',
        'pickup_latitude',
        'pickup_longitude',
        'pickup_address',
        'destination_latitude',
        'destination_longitude',
        'destination_address',
        'status',
        'estimated_distance',
        'estimated_duration',
        'estimated_fare',
        'agreed_fare',
        'fare_mode',
        'offered_fare',
        'promo_code',
        'promo_discount',
        'trip_type',
        'pricing_snapshot',
        'scheduled_at',
        'recurring_ride_id',
        'dispatch_started_at',
        'intercity_route_id',
        'actual_distance',
        'actual_duration',
        'actual_fare',
        'surge_multiplier',
        'payment_method',
        'payment_status',
        'route_polyline',
        'started_at',
        'picked_up_at',
        'dropped_at',
        'completed_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'cancellation_reason_id',
        'cancellation_comment',
        'female_driver_preferred',
        'female_driver_unavailable',
        'women_mode',
        'male_captain_consent',
        'gender_match_state',
        'consent_requested_at',
        'with_children',
        'child_count',
        'child_seat_required',
        'unaccompanied_child',
        'child_passenger_name',
        'child_passenger_age',
        'pickup_code',
        'dropoff_code',
        'pickup_code_verified_at',
        'dropoff_code_verified_at',
        'stop_request_state',
        'stop_request_reason',
        'stop_requested_at',
        'stop_decided_at',
        'fallback_available',
        'fallback_to_any_driver_accepted',
        'driver_pickup_distance_km',
        'waiting_started_at',
        'rating_by_rider',
        'rating_by_driver',
        'rider_completed_dismissed_at',
        'driver_completed_dismissed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => RideStatus::class,
            'scheduled_at' => 'datetime',
            'pricing_snapshot' => 'array',
            'dispatch_started_at' => 'datetime',
            'estimated_distance' => 'decimal:2',
            'estimated_duration' => 'integer',
            'estimated_fare' => 'decimal:2',
            'agreed_fare' => 'decimal:2',
            'actual_distance' => 'decimal:2',
            'actual_duration' => 'integer',
            'actual_fare' => 'decimal:2',
            'surge_multiplier' => 'decimal:2',
            'driver_pickup_distance_km' => 'decimal:2',
            'started_at' => 'datetime',
            'picked_up_at' => 'datetime',
            'dropped_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'waiting_started_at' => 'datetime',
            'female_driver_preferred' => 'boolean',
            'female_driver_unavailable' => 'boolean',
            'women_mode' => 'boolean',
            'male_captain_consent' => 'boolean',
            'consent_requested_at' => 'datetime',
            'with_children' => 'boolean',
            'child_count' => 'integer',
            'child_seat_required' => 'boolean',
            'unaccompanied_child' => 'boolean',
            'child_passenger_age' => 'integer',
            'pickup_code_verified_at' => 'datetime',
            'dropoff_code_verified_at' => 'datetime',
            'stop_requested_at' => 'datetime',
            'stop_decided_at' => 'datetime',
            'fallback_available' => 'boolean',
            'fallback_to_any_driver_accepted' => 'boolean',
            'rating_by_rider' => 'boolean',
            'rating_by_driver' => 'boolean',
            'rider_completed_dismissed_at' => 'datetime',
            'driver_completed_dismissed_at' => 'datetime',
            'promo_discount' => 'decimal:2',
            'stationary_since' => 'datetime',
            'stationary_lat' => 'decimal:7',
            'stationary_lng' => 'decimal:7',
            'stationary_prompt_at' => 'datetime',
            'stationary_ack_at' => 'datetime',
            'stationary_alert_at' => 'datetime',
        ];
    }

    public function rider()
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function vehicleType()
    {
        return $this->belongsTo(VehicleType::class);
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function offers()
    {
        return $this->hasMany(RideDriverOffer::class);
    }

    public function statusHistories()
    {
        return $this->hasMany(RideStatusHistory::class);
    }
}
