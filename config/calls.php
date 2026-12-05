<?php

return [
    // In-app voice call between rider and captain: WebRTC, our server only carries the signaling.
    // No phone numbers and no telephony provider. Off until he switches it on in the admin panel.
    'enabled' => (bool) env('IN_APP_CALLS_ENABLED', false),

    // How long a ringing or live call stays valid before it is treated as over.
    'ttl_minutes' => (int) env('IN_APP_CALLS_TTL', 30),

    // Free STUN servers are enough for most home and mobile networks.
    'stun' => [
        'stun:stun.l.google.com:19302',
        'stun:stun1.l.google.com:19302',
    ],

    // A TURN relay is needed when both sides sit behind strict carrier NAT. That costs money,
    // so it is empty by default and the app must handle a call that cannot connect.
    'turn' => [
        'url' => env('IN_APP_CALLS_TURN_URL'),
        'username' => env('IN_APP_CALLS_TURN_USERNAME'),
        'credential' => env('IN_APP_CALLS_TURN_CREDENTIAL'),
    ],
];
