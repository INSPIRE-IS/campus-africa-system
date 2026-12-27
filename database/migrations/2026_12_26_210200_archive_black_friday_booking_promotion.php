<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class ArchiveBlackFridayBookingPromotion extends Migration
{
    private const KEY = 'black-friday-2026';

    public function up()
    {
        // Historical reference only. Never read an old production switch or replay WP writes.
        $now = now();
        DB::table('booking_promotions')->insert([
            'campaign_key' => self::KEY,
            'name' => 'Black Friday & Cyber Monday 2026',
            'type' => 'fixed_fee',
            'booking_year' => 2027,
            'enabled' => false,
            'starts_at' => '2026-11-26 20:00:00',
            'ends_at' => '2026-12-01 00:00:00',
            'rules' => json_encode([
                'fee' => 250,
                'excluded_property_ids' => [5, 6],
                'residences' => [
                    1592 => '49-jorissen', 1623 => '80-jorissen', 1108 => 'braamlofts',
                    1653 => 'ymca', 3871 => 'rennie-house-apartments', 4130 => 'park-mews',
                ],
                'publish_fees' => false,
                'publish_text' => false,
                'history' => [
                    'source' => 'wordpress:black-friday-booking-fee',
                    'scope' => 'WordPress-wide base fees and nonblank overrides at the six listed residences. Not restricted by booking year in WordPress.',
                    'restored' => true,
                    'snapshot' => 'wordpress-promotions/black-friday-2026.json',
                ],
            ], JSON_THROW_ON_ERROR),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down()
    {
        DB::table('booking_promotions')->where('campaign_key', self::KEY)->where('enabled', false)->delete();
    }
}
