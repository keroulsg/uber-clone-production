<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Demo data on a throwaway instance
    |--------------------------------------------------------------------------
    |
    | DemoSeeder creates admin@test.com, rider@test.com and driver@test.com with
    | the password "password123", plus the Cairo and Giza service areas and the
    | vehicle types. It refuses to run outside APP_ENV=local.
    |
    | Set ALLOW_DEMO_SEED=true only on a trial instance that holds nothing real,
    | and turn it off (or delete the accounts) before the app is used for real.
    |
    */

    'allow_seed' => (bool) env('ALLOW_DEMO_SEED', false),
];
