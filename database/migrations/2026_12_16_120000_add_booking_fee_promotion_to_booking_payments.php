<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddBookingFeePromotionToBookingPayments extends Migration
{
    public function up()
    {
        Schema::table('booking_payments', function (Blueprint $table) {
            $table->string('booking_fee_promotion', 64)->nullable();
        });
    }

    public function down()
    {
        Schema::table('booking_payments', function (Blueprint $table) {
            $table->dropColumn('booking_fee_promotion');
        });
    }
}
