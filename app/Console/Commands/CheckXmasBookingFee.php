<?php

namespace App\Console\Commands;

use App\Services\XmasBookingFeePromotion;
use Illuminate\Console\Command;

class CheckXmasBookingFee extends Command
{
    protected $signature = 'booking:xmas-bonanza {--fee=} {--year=} {--property=}';
    // reports on the Xmas booking-fee promotion status and optionally previews a normal fee for a given year and property ID
    // php artisan booking:xmas-bonanza
    // 
    // php artisan booking:xmas-bonanza --fee=500 --year=2027 --property=10

    protected $description = 'Show the Xmas booking-fee promotion status and optionally preview a normal fee';

    public function handle(XmasBookingFeePromotion $promotion): int
    {
        $config = config('xmas_booking_fee');
        [$starts, $ends] = $promotion->window();
        $this->line('Booking year: ' . $config['booking_year']);
        $this->line('Window: ' . $starts->toIso8601String() . ' to ' . $ends->toIso8601String() . ' (exclusive)');
        $this->line('Discount: ' . $config['discount_percent'] . '%');
        $this->line('Enabled: ' . ($config['enabled'] ? 'yes' : 'no'));
        $this->line('Active now: ' . ($promotion->active() ? 'yes' : 'no'));
        $this->line('Excluded local property IDs: ' . (implode(', ', $config['excluded_property_ids']) ?: 'none'));

        if ($this->option('fee') !== null) {
            $fee = $this->option('fee');
            $property = $this->option('property');
            if (!is_numeric($fee) || (float) $fee < 0 || !ctype_digit((string) $property) || (int) $property < 1) {
                $this->error('Supply a non-negative --fee and a positive local --property ID.');
                return 1;
            }
            $year = $this->option('year') ?? $config['booking_year'];
            $result = $promotion->previewFee($fee, $year, $property);
            $this->line('During-window preview: R' . ($result ?? $fee) . ($result === null ? ' (unchanged)' : ''));
        }

        return 0;
    }
}
