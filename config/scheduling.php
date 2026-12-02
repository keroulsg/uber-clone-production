<?php

return [
    'min_lead_minutes' => (int) env('SCHEDULE_MIN_LEAD', 15),
    'max_lead_days' => (int) env('SCHEDULE_MAX_DAYS', 7),
    // Driver search starts this long before the pickup time
    'dispatch_lead_minutes' => (int) env('SCHEDULE_DISPATCH_LEAD', 10),
    'max_open_per_rider' => (int) env('SCHEDULE_MAX_OPEN', 5),
];
