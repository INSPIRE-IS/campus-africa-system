<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class ScheduleDecemberBookingPromotions extends Migration
{
    public function up()
    {
        // Preserve the confirmed live schedule even after the old Forge flags are removed.
        $christmas = [
            1592 => '49-jorissen', 1623 => '80-jorissen', 1108 => 'braamlofts',
            1653 => 'ymca', 3871 => 'rennie-house-apartments', 4130 => 'park-mews',
        ];
        $cutover = '2026-12-27 00:00:00';
        $now = now();
        DB::table('booking_promotions')->insert([
            [
                'campaign_key' => 'xmas-bonanza-2026',
                'name' => 'Xmas Bonanza',
                'type' => 'percentage',
                'booking_year' => 2027,
                'enabled' => true,
                'starts_at' => '2026-12-18 00:00:00',
                'ends_at' => $cutover,
                'rules' => json_encode([
                    'discount_percent' => 30,
                    'excluded_property_ids' => [5, 6],
                    'residences' => $christmas,
                    'message' => 'Xmas Bonanza: 30% off eligible 2027 booking fees. The discount is applied when you book online from 18-27 December.',
                    'publish_text' => true,
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'campaign_key' => 'year-end-2026',
                'name' => 'Year-end R200 booking fee',
                'type' => 'fixed_fee_with_exceptions',
                'booking_year' => 2027,
                'enabled' => true,
                'starts_at' => $cutover,
                'ends_at' => '2027-01-07 00:00:00',
                'rules' => json_encode([
                    'fee' => 200,
                    // WordPress room IDs, not the local room_types primary keys.
                    'room_fees' => [1849 => 150, 1852 => 150],
                    'residences' => $christmas + [1633 => 'dunvista-mansions', 1639 => 'wynton-joy'],
                    'message' => 'New 2027 bookings: R200 booking fee from 27 December to 6 January. Existing R150 two-sharing fees remain unchanged.',
                    'publish_text' => true,
                    'publish_fees' => true,
                    // One-time price corrections, NOT promotional booking fees.
                    // Guard both the post identity and the pre-change monthly rent.
                    'permanent_rentals' => [
                        1848 => ['slug' => '49-jorissen-single-room-2-bedroom-apartment', 'from' => 7000, 'to' => 6890],
                        1847 => ['slug' => '49-jorissen-single-room-3-bedroom-apartment', 'from' => 6300, 'to' => 5990],
                        1843 => ['slug' => '49-jorissen-single-room-4-bedroom-apartment', 'from' => 6100, 'to' => 5970],
                    ],
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ],
        ]);
    }

    public function down()
    {
        if (DB::table('booking_promotion_snapshots')->whereIn('campaign_key', ['xmas-bonanza-2026', 'year-end-2026'])
            ->where('status', '!=', 'restored')->exists()) {
            throw new RuntimeException('Restore WordPress before rolling back the December offers.');
        }
        DB::table('booking_promotions')->whereIn('campaign_key', ['xmas-bonanza-2026', 'year-end-2026'])->delete();
    }
}
