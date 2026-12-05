<?php

return [
    // When on, a captain must have an approved selfie to go online.
    'required' => (bool) env('SELFIE_CHECK_REQUIRED', false),

    // How long an approved selfie is good for before the captain has to send a new one.
    'valid_days' => (int) env('SELFIE_VALID_DAYS', 30),
];
