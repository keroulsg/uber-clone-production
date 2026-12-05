<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateRideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'pickup_latitude' => 'required|numeric|between:-90,90',
            'pickup_longitude' => 'required|numeric|between:-180,180',
            'pickup_address' => 'required|string|max:500',
            'destination_latitude' => 'required_unless:trip_type,intercity|required_without:intercity_route_id|nullable|numeric|between:-90,90',
            'destination_longitude' => 'required_unless:trip_type,intercity|required_without:intercity_route_id|nullable|numeric|between:-180,180',
            'destination_address' => 'required_unless:trip_type,intercity|nullable|string|max:500',
            'vehicle_type_id' => 'required_unless:trip_type,intercity|required_without:intercity_route_id|nullable|exists:vehicle_types,id',
            'payment_method' => ['nullable', 'string', 'in:'.implode(',', array_filter(array_merge(config('payments.methods', ['cash', 'instapay']), config('payments.wallet_enabled') ? ['wallet'] : [])))],
            'female_driver_preferred' => 'nullable|boolean',
            'women_mode' => 'nullable|boolean',
            'male_captain_consent' => 'nullable|boolean',
            'with_children' => 'nullable|boolean',
            'child_count' => 'nullable|integer|min:1|max:4',
            'child_seat_required' => 'nullable|boolean',
            'unaccompanied_child' => 'nullable|boolean',
            'child_passenger_name' => 'nullable|string|max:60',
            'child_passenger_age' => 'nullable|integer|min:1|max:17',
            'trip_type' => 'nullable|in:local,intercity',
            'intercity_route_id' => 'nullable|exists:intercity_routes,id',
            'scheduled_at' => 'nullable|date',
            'fare_mode' => 'nullable|in:fixed,negotiated',
            'offered_fare' => 'required_if:fare_mode,negotiated|nullable|numeric|min:1',
            'promo_code' => 'nullable|string|max:40',
        ];
    }
}
