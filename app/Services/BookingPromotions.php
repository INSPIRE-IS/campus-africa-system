<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingPromotion;
use App\Models\OnlinePayments;
use App\Models\StudentsInfo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BookingPromotions
{
    public function active($year = null, ?CarbonImmutable $at = null): ?BookingPromotion
    {
        $time = ($at ?: CarbonImmutable::now())->setTimezone(BookingPromotion::TIMEZONE)->toDateTimeString();
        $matches = BookingPromotion::where('enabled', true)
            ->when($year !== null, function ($query) use ($year) {
                $query->where('booking_year', (int) $year);
            })
            ->where('starts_at', '<=', $time)
            ->where('ends_at', '>', $time)
            ->limit(2)->get();

        if ($matches->count() > 1) {
            throw new RuntimeException('Overlapping booking promotions. Check booking:promotions status.');
        }

        return $matches->first();
    }

    public function quote($fee, $year, $propertyId, $wpRoomId): ?array
    {
        if (!is_numeric($fee) || $fee <= 0 || !ctype_digit((string) $year)) {
            return null;
        }

        $offer = $this->active($year);
        return $offer ? $offer->quote($fee, $propertyId, $wpRoomId) : null;
    }

    // An empty update leaves the existing fee, promotion and proof workflow intact.
    public function roomChangeFee(Booking $booking, StudentsInfo $student, $standardFee, $propertyId, $wpRoomId): array
    {
        $payment = $booking->bookingPayment;
        if ($payment && ((int) $payment->booking_fee_waived === 1 || (int) $payment->rob_b_waived === 2)) {
            return [];
        }

        // A zero fee can be auto-approved without a payment. Recheck eligibility
        // when moving from a fee-exempt room to a chargeable one.
        if ((int) $student->fee_approved === 1 || (int) $student->rob_10_fee === 1
            || ((int) $student->rob_10_fee === 2 && (float) ($payment->booking_fee ?? $booking->room_rate) > 0)) {
            return [];
        }

        $references = array_filter([$booking->booking_code, $booking->booking_payment_ref]);
        if ($references && OnlinePayments::where('userUid', $booking->userId)
            ->whereIn('reference', $references)->where('status', 'Approved')->exists()) {
            return [];
        }

        $quote = $this->quote($standardFee, $booking->year, $propertyId, $wpRoomId);
        return [
            'booking_fee' => $quote['fee'] ?? $standardFee,
            'booking_fee_promotion' => $quote['campaign'] ?? null,
            'booking_fee_waived' => 0,
            'rob_b_waived' => 0,
        ];
    }

    public function validateSchedule(): void
    {
        $previous = [];
        foreach (BookingPromotion::where('enabled', true)->orderBy('starts_at')->get() as $offer) {
            $offer->validateRules();
            $keys = [$offer->booking_year];
            if (!empty($offer->rules['publish_fees']) || !empty($offer->rules['publish_text'])) {
                // WordPress has only one price and message per post, shared by all years.
                $keys[] = 'wordpress';
            }
            foreach ($keys as $key) {
                if (isset($previous[$key]) && $previous[$key]->ends_at > $offer->starts_at) {
                    throw new RuntimeException("Overlapping offers: {$previous[$key]->campaign_key} and {$offer->campaign_key}.");
                }
                $previous[$key] = $offer;
            }
        }
    }

    public function websiteOffer(CarbonImmutable $at): ?BookingPromotion
    {
        return BookingPromotion::where('enabled', true)->get()->first(function ($offer) use ($at) {
            return $offer->activeAt($at) && (!empty($offer->rules['publish_fees']) || !empty($offer->rules['publish_text']));
        });
    }

    public static function residences()
    {
        return self::standardFees(json_decode(file_get_contents('https://www.campusafrica.co.za/wp-json/wp/v2/residences')), 'booking_fee');
    }

    public static function rooms()
    {
        return self::standardFees(json_decode(file_get_contents('https://www.campusafrica.co.za/wp-json/wp/v2/rooms?per_page=100')), 'booking_fee_override');
    }

    // WordPress also feeds historic bookings, other years and admin recalculation.
    // Remove only the temporary display overrides before the normal funding rules run.
    public static function standardFees($posts, string $field)
    {
        if (!is_array($posts)) {
            return $posts;
        }
        $snapshots = DB::table('booking_promotion_snapshots')->where('status', '!=', 'restored')
            ->where('endpoint', config('services.wordpress.url'))->pluck('targets');
        foreach ($snapshots as $snapshot) {
            foreach (json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR) as $target) {
                if ($target['field'] !== $field) {
                    continue;
                }
                foreach ($posts as $post) {
                    if ((int) $post->id === $target['id'] && isset($post->acf->$field)
                        && (string) $post->acf->$field === (string) $target['promotion_value']) {
                        $post->acf->$field = $target['original_value'];
                    }
                }
            }
        }

        return $posts;
    }
}
