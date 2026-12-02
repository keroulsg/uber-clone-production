<?php

return [
    // Launch scope: cash and InstaPay only. The rider pays the driver directly
    // after the trip; the platform records its commission as driver debt.
    'methods' => ['cash', 'instapay'],

    // In-app wallet is disabled at launch. The wallet top-up endpoint credited
    // any amount with no payment, so it must stay off until a real gateway exists.
    'wallet_enabled' => (bool) env('PAYMENTS_WALLET_ENABLED', false),

    'default_method' => 'cash',

    // Where drivers send commission payments (shown in the driver app).
    'platform_instapay_address' => env('PLATFORM_INSTAPAY_ADDRESS'),
];
