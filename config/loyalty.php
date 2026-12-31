<?php

/*
 * Defaults for loyalty and trip bonuses. An admin can override any of this from the admin screen
 * (stored in the settings table under "loyalty_config"). Points, tiers and progress are always visible.
 * Everything that costs the platform money (rider discounts, captain commission cuts, bonus awards)
 * only runs while "programs_enabled" is true, and it ships OFF until the owner switches it on.
 */
return [
    'programs_enabled' => (bool) env('LOYALTY_PROGRAMS_ENABLED', false),
    'timezone' => 'Africa/Cairo',

    'rider' => [
        'points_per_10_egp' => 1,        // 1 point per full 10 EGP of fare, at least 1 per qualifying trip
        'expiry_months' => 12,           // points expire; tier is based on points earned in the last 12 months
        'tiers' => [
            ['name' => 'bronze', 'name_ar' => 'برونزي', 'min_points' => 0, 'discount_pct' => 0, 'discount_cap' => 0],
            ['name' => 'silver', 'name_ar' => 'فضي', 'min_points' => 200, 'discount_pct' => 0, 'discount_cap' => 0, 'priority_support' => true],
            ['name' => 'gold', 'name_ar' => 'ذهبي', 'min_points' => 600, 'discount_pct' => 5, 'discount_cap' => 15, 'priority_support' => true],
            ['name' => 'platinum', 'name_ar' => 'بلاتيني', 'min_points' => 1500, 'discount_pct' => 10, 'discount_cap' => 30, 'priority_support' => true],
        ],

        // The five ranks from concept board 04. Lifetime completed trips: a rank
        // never drops. Points stay the tier's business, ranks are identity only.
        'ranks' => [
            ['code' => 'mosafer', 'name' => 'Mosafer', 'name_ar' => 'مسافر', 'min_trips' => 1, 'min_referrals' => 0],
            ['code' => 'andy', 'name' => 'Andy', 'name_ar' => 'أندي', 'min_trips' => 5, 'min_referrals' => 0],
            ['code' => 'bek', 'name' => 'Bek', 'name_ar' => 'بك', 'min_trips' => 20, 'min_referrals' => 2],
            ['code' => 'pasha', 'name' => 'Pasha', 'name_ar' => 'باشا', 'min_trips' => 50, 'min_referrals' => 0],
            ['code' => 'saheb_seraya', 'name' => 'Saheb El-Seraya', 'name_ar' => 'صاحب السرايا', 'min_trips' => 120, 'min_referrals' => 5],
        ],
    ],

    'captain' => [
        'points_per_trip' => 10,
        'window_days' => 90, // tier looks at the last 90 days
        'tiers' => [
            ['name' => 'bronze', 'name_ar' => 'برونزي', 'min_trips' => 0, 'min_rating' => 0, 'min_acceptance' => 0, 'commission_reduction_pct' => 0],
            ['name' => 'silver', 'name_ar' => 'فضي', 'min_trips' => 60, 'min_rating' => 4.6, 'min_acceptance' => 0, 'commission_reduction_pct' => 1],
            ['name' => 'gold', 'name_ar' => 'ذهبي', 'min_trips' => 150, 'min_rating' => 4.7, 'min_acceptance' => 80, 'commission_reduction_pct' => 2],
            ['name' => 'platinum', 'name_ar' => 'بلاتيني', 'min_trips' => 300, 'min_rating' => 4.8, 'min_acceptance' => 85, 'commission_reduction_pct' => 3],
        ],

        // The five ranks from concept board 03. Lifetime completed trips, plus the
        // rating the board prints. Complaints, the safety course and the quality
        // sign-off are printed on the board but have no data behind them yet, so
        // they are shown to the captain as text and checked by hand, never here.
        'ranks' => [
            ['code' => 'arabgy', 'name' => 'Arabgy', 'name_ar' => 'عربجي', 'min_trips' => 25, 'min_rating' => 4.3],
            ['code' => 'hantourgy', 'name' => 'Hantourgy', 'name_ar' => 'حنطورجي', 'min_trips' => 100, 'min_rating' => 4.7],
            ['code' => 'moallem_taqa', 'name' => 'Moallem El-Taqa', 'name_ar' => 'معلم الطاقة', 'min_trips' => 300, 'min_rating' => 4.7],
            ['code' => 'sheikh_hanata', 'name' => 'Sheikh El-Hanata', 'name_ar' => 'شيخ الحناطة', 'min_trips' => 700, 'min_rating' => 4.8],
            ['code' => 'captain_diwan', 'name' => 'Captain El-Diwan', 'name_ar' => 'كابتن الديوان', 'min_trips' => 1500, 'min_rating' => 4.9],
        ],
    ],

    // A trip only counts for points and bonuses when it passes all of these
    'abuse' => [
        'min_trip_km' => 1.0,
        'min_trip_minutes' => 3,
        'max_trips_same_pair_per_day' => 2,
    ],
];
