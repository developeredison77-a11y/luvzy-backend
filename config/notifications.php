<?php

declare(strict_types=1);

return [
    // Campaign quiet hours are wall-clock times in this timezone (schedules themselves stay in UTC).
    'quiet_hours_timezone' => env('NOTIFICATIONS_QUIET_HOURS_TIMEZONE', 'Asia/Kolkata'),

    // "Active" audience: members seen within this many days; everyone else is "inactive".
    'active_days' => 7,

    // At most this many promotional campaign notifications per member per 24 hours (a campaign may set its own cap).
    'promotional_frequency_cap' => 3,

    // The same template is not sent to the same member again within this many hours (a campaign may set its own window; 0 = off).
    'campaign_dedupe_hours' => 12,

    // Most individual members one campaign may name.
    'max_individual_recipients' => 50,
];
