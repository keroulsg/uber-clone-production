<?php

return [
    // A referral qualifies when the invited person completes a ride worth at least this much (EGP).
    'min_fare' => (float) env('REFERRAL_MIN_FARE', 50),
    // Recorded on the referral when an admin marks the reward paid. Payment itself is manual (cash or InstaPay).
    'reward_amount' => (float) env('REFERRAL_REWARD', 30),
];
