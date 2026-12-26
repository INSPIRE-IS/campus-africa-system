<?php

return [
    // Original snapshot identity for the Christmas handoff, not a live switch.
    'enabled' => false,
    // Use a new campaign key before scheduling a different offer.
    'campaign' => 'xmas-bonanza-2026',
    'timezone' => 'Africa/Johannesburg',
    'starts_at' => '2026-12-18 00:00:00',
    'ends_at' => '2026-12-28 00:00:00', // Exclusive.
    'message' => 'Xmas Bonanza: 30% off eligible 2027 booking fees. The discount is applied when you book online from 18-27 December.',
    'requires_xmas_booking_fee' => true,
    // WordPress residence post IDs and expected slugs, not Laravel property IDs.
    'residences' => [
        1592 => '49-jorissen',
        1623 => '80-jorissen',
        1108 => 'braamlofts',
        1653 => 'ymca',
        3871 => 'rennie-house-apartments',
        4130 => 'park-mews',
    ],
];
