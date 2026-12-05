<?php

return [
    // Women's mode: a rider asks for a female captain and no male captain is offered without her yes.
    'enabled' => (bool) env('WOMEN_MODE_ENABLED', true),

    // Give a female captain this long to take the ride before asking the rider whether a male captain is acceptable.
    'consent_after_seconds' => (int) env('WOMEN_MODE_CONSENT_AFTER', 45),

    // If the rider neither allows a male captain nor cancels, stop searching after this long.
    'max_wait_seconds' => (int) env('WOMEN_MODE_MAX_WAIT', 900),

    // Privacy: when true, a captain's gender is only sent to the rider on women's mode and family rides.
    // Off by default so existing app builds keep receiving the field they already read.
    'hide_captain_gender' => (bool) env('WOMEN_MODE_HIDE_CAPTAIN_GENDER', false),

    // A child travelling alone: the handover code length and the ages the app may accept.
    // The minimum age is a placeholder until the lawyer confirms what the licence allows.
    'handover_code_length' => 4,
    'min_unaccompanied_age' => (int) env('WOMEN_MODE_MIN_CHILD_AGE', 6),
    'max_unaccompanied_age' => 17,

    // Rides for a child travelling alone are a separate thing from women's mode and ship OFF.
    // Off means the booking is refused with CHILD_RIDES_DISABLED, so the apps hide the option.
    // Flip it from the admin panel; the setting wins over this value.
    'child_rides_enabled' => (bool) env('CHILD_RIDES_ENABLED', false),

    // Family rides: children the rider may declare, and the seat types a captain can carry.
    'max_children' => 4,
    'child_seat_types' => ['seat', 'booster'],
];
