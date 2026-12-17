<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class BookingPayment extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'booking_payments';

    protected $fillable = [
        'bookingId',
        'booking_fee',
        'booking_fee_promotion',
        'booking_fee_waived',
        'rob_b_waived',
        'loan_admin_fee',
        'loan_admin_fee_waived',
        'rob_loan_waived',
        'deposit',
        'deposit_waived',
        'rob_deposit_waived',
        'monthly_rental',
        'monthly_rental_total',
        'total_funded',
        'total_top_up',
        'reason_booking_fee',
        'reason_admin_fee',
        'reason_deposit',
        'reason_booking_fee_reject',
        'reason_admin_fee_reject',
        'reason_deposit_reject',
        'funded_monthly',
        'nsfas_rate',
        'monthly_pop_due_date',
        'monthly_pop_amount',
        'send_to_student',
        'send_to_sponsor',
    ];

    public function booking()
    {
        return $this->hasOne("App\Models\Booking", "id", "bookingId");
    }

    public function promotionalFee($bookingRate): ?int
    {
        if (!$this->booking_fee_promotion || $this->booking_fee === null) {
            return null;
        }

        if ((int) $this->rob_b_waived === 2
            || ((int) $this->booking_fee_waived === 1 && (string) $bookingRate === '0')) {
            return 0;
        }

        return (int) $this->booking_fee;
    }
}
