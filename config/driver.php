<?php

return [
    // Unpaid platform commission at which a driver is locked from going online.
    // Admin can override at runtime with the `driver_debt_limit` setting.
    'debt_limit' => (float) env('DRIVER_DEBT_LIMIT', 500.00),

    // Warn the driver once debt reaches this share of the limit.
    'debt_warning_ratio' => (float) env('DRIVER_DEBT_WARNING_RATIO', 0.7),
];
