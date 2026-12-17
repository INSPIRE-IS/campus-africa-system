<?php

namespace Tests\Feature;

use App\Models\BookingPayment;
use App\Services\XmasBookingFeePromotion;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class XmasBookingFeePromotionTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_discount_only_runs_inside_the_configured_window(): void
    {
        config(['xmas_booking_fee.enabled' => true]);
        $promotion = app(XmasBookingFeePromotion::class);

        CarbonImmutable::setTestNow('2026-12-17T23:59:59+02:00');
        $this->assertNull($promotion->discountedFee(500, 2027, 10));
        CarbonImmutable::setTestNow('2026-12-18T00:00:00+02:00');
        $this->assertSame(350, $promotion->discountedFee(500, 2027, 10));
        CarbonImmutable::setTestNow('2026-12-27T23:59:59+02:00');
        $this->assertSame(175, $promotion->discountedFee('250', '2027', 10));
        CarbonImmutable::setTestNow('2026-12-28T00:00:00+02:00');
        $this->assertNull($promotion->discountedFee(500, 2027, 10));
    }

    public function test_exclusions_year_and_existing_zero_fees_are_respected(): void
    {
        config(['xmas_booking_fee.enabled' => true, 'xmas_booking_fee.excluded_property_ids' => ['10']]);
        CarbonImmutable::setTestNow('2026-12-18T08:00:00+02:00');
        $promotion = app(XmasBookingFeePromotion::class);

        $this->assertNull($promotion->discountedFee(500, 2027, 10));
        $this->assertNull($promotion->discountedFee(500, 2026, 11));
        $this->assertNull($promotion->discountedFee(0, 2027, 11));
        $this->assertNull($promotion->discountedFee(null, 2027, 11));
        $this->assertSame(354, $promotion->discountedFee(505, 2027, 11));
    }

    public function test_preview_is_available_when_discount_is_disabled(): void
    {
        config(['xmas_booking_fee.enabled' => false]);
        CarbonImmutable::setTestNow('2026-12-18T08:00:00+02:00');
        $this->assertNull(app(XmasBookingFeePromotion::class)->discountedFee(500, 2027, 10));

        $this->artisan('booking:xmas-bonanza', ['--fee' => '500', '--property' => '10'])
            ->expectsOutput('Enabled: no')
            ->expectsOutput('During-window preview: R350')
            ->assertExitCode(0);
    }

    public function test_configured_campaign_excludes_dunvista_and_wynton_joy(): void
    {
        config(['xmas_booking_fee.enabled' => true]);
        CarbonImmutable::setTestNow('2026-12-18T08:00:00+02:00');
        $promotion = app(XmasBookingFeePromotion::class);

        $this->assertNull($promotion->discountedFee(350, 2027, 5));
        $this->assertNull($promotion->discountedFee(150, 2027, 6));
        $this->assertSame(350, $promotion->discountedFee(500, 2027, 10));
    }

    public function test_saved_promotional_fees_are_not_recalculated_and_approved_waivers_win(): void
    {
        config(['xmas_booking_fee.enabled' => false]);
        $payment = new BookingPayment(['booking_fee' => 350, 'booking_fee_promotion' => 'xmas-bonanza-2026']);

        $this->assertSame(350, $payment->promotionalFee(500));
        $payment->rob_b_waived = 2;
        $this->assertSame(0, $payment->promotionalFee(350));
        $this->assertNull((new BookingPayment(['booking_fee' => 500]))->promotionalFee(500));
    }

    public function test_a_full_discount_quotes_and_preserves_a_zero_booking_fee(): void
    {
        config(['xmas_booking_fee.enabled' => true, 'xmas_booking_fee.discount_percent' => 100]);
        CarbonImmutable::setTestNow('2026-12-18T08:00:00+02:00');
        $promotion = app(XmasBookingFeePromotion::class);

        $fee = $promotion->discountedFee(500, 2027, 10);
        $this->assertSame(0, $fee);
        $this->assertNull($promotion->discountedFee(500, 2026, 10));
        $this->assertNull($promotion->discountedFee(500, 2027, 5));
        $this->assertNull($promotion->discountedFee(0, 2027, 10));
        $this->artisan('booking:xmas-bonanza', ['--fee' => '500', '--property' => '10'])
            ->expectsOutput('During-window preview: R0')
            ->assertExitCode(0);

        CarbonImmutable::setTestNow('2026-12-28T00:00:00+02:00');
        $payment = new BookingPayment(['booking_fee' => $fee, 'booking_fee_promotion' => 'test-campaign']);
        $this->assertSame(0, $payment->promotionalFee(500));
        $this->assertNull($promotion->discountedFee(500, 2027, 10));
    }

    public function test_invalid_percentages_do_not_discount_and_partial_discounts_stay_positive(): void
    {
        $promotion = app(XmasBookingFeePromotion::class);
        foreach ([0, -1, 101, 'invalid'] as $discount) {
            config(['xmas_booking_fee.discount_percent' => $discount]);
            $this->assertNull($promotion->previewFee(500, 2027, 10));
        }

        config(['xmas_booking_fee.discount_percent' => 99.9]);
        $this->assertSame(1, $promotion->previewFee(500, 2027, 10));
    }
}
