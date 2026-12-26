<?php

return [
    // Legacy preview only. The live schedule is in booking_promotions.
    'enabled' => false,
    'campaign' => 'xmas-bonanza-2026',
    'booking_year' => 2027,
    'timezone' => 'Africa/Johannesburg',
    'starts_at' => '2026-12-18 00:00:00',
    'ends_at' => '2026-12-28 00:00:00', // Exclusive.
    'discount_percent' => 30,
    // Use local property IDs from the property table, not WordPress post IDs.
    'excluded_property_ids' => [
        5, // Dunvista Mansions
        6, // Wynton Joy
    ],
];
