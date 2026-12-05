<?php

return [
    // "Is the captain still in the car?" A captain who has not moved on an active ride for
    // stationary_minutes is asked to confirm. A short stop, a red light or crawling traffic
    // never reaches this: any real movement (movement_meters away from the spot) resets the timer.
    'stationary_enabled' => (bool) env('RIDE_STATIONARY_CHECK', true),

    // How long in the same place before the captain is asked.
    'stationary_minutes' => (int) env('RIDE_STATIONARY_MINUTES', 10),

    // How long he has to answer before the office and the rider are told.
    'answer_minutes' => (int) env('RIDE_STATIONARY_ANSWER_MINUTES', 2),

    // Moving this far from the spot counts as movement and resets the timer.
    'movement_meters' => (int) env('RIDE_STATIONARY_MOVEMENT_METERS', 30),
];
