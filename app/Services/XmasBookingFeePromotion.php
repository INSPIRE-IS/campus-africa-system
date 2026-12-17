<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class XmasBookingFeePromotion
{
    public function window(): array
    {
        $timezone = config('xmas_booking_fee.timezone');

        return [
            CarbonImmutable::parse(config('xmas_booking_fee.starts_at'), $timezone),
            CarbonImmutable::parse(config('xmas_booking_fee.ends_at'), $timezone),
        ];
    }

    public function active(): bool
    {
        if (!config('xmas_booking_fee.enabled')) {
            return false;
        }

        [$starts, $ends] = $this->window();
        $now = CarbonImmutable::now($starts->getTimezone());

        return $now->gte($starts) && $now->lt($ends);
    }

    public function discountedFee($normalFee, $year, $propertyId): ?int
    {
        if (!$this->active()) {
            return null;
        }

        return $this->previewFee($normalFee, $year, $propertyId);
    }

    public function previewFee($normalFee, $year, $propertyId): ?int
    {
        $discount = config('xmas_booking_fee.discount_percent');
        $excluded = array_map('intval', config('xmas_booking_fee.excluded_property_ids', []));

        if ((string) $year !== (string) config('xmas_booking_fee.booking_year')
            || (int) $propertyId <= 0
            || in_array((int) $propertyId, $excluded, true)
            || !is_numeric($normalFee) || (float) $normalFee <= 0
            || !is_numeric($discount) || $discount <= 0 || $discount > 100) {
            return null;
        }

        if ((float) $discount === 100.0) {
            return 0;
        }

        // The existing booking fee columns store whole rand.
        return max(1, (int) round((float) $normalFee * (100 - $discount) / 100, 0, PHP_ROUND_HALF_UP));
    }
}
