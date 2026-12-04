<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntercityRoute extends Model
{
    protected $fillable = [
        'origin_area_id', 'destination_name', 'destination_governorate', 'destination_latitude',
        'destination_longitude', 'vehicle_type_id', 'distance_km', 'price', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'price' => 'decimal:2'];
    }

    /** @return BelongsTo<ServiceArea, $this> */
    public function originArea(): BelongsTo
    {
        return $this->belongsTo(ServiceArea::class, 'origin_area_id');
    }

    /** @return BelongsTo<VehicleType, $this> */
    public function vehicleType(): BelongsTo
    {
        return $this->belongsTo(VehicleType::class);
    }
}
