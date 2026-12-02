<?php

return [
    // When no active service area exists: false = allow everywhere (dev), true = refuse bookings.
    // Set true in production so a missing seed never silently opens the whole country.
    'enforce_when_empty' => (bool) env('SERVICE_AREA_ENFORCE_WHEN_EMPTY', false),
];
