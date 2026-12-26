<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateBookingPromotionsTable extends Migration
{
    public function up()
    {
        Schema::create('booking_promotions', function (Blueprint $table) {
            $table->id();
            $table->string('campaign_key', 64)->unique();
            $table->string('name');
            $table->string('type', 40);
            $table->unsignedSmallInteger('booking_year');
            $table->boolean('enabled')->default(false);
            // Wall clock time in Africa/Johannesburg; ends_at is exclusive.
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->json('rules');
            $table->timestamps();
            $table->index(['enabled', 'booking_year', 'ends_at']);
        });

        // Keep the original remote values out of editable pricing rules.
        Schema::create('booking_promotion_snapshots', function (Blueprint $table) {
            $table->string('campaign_key', 64)->primary();
            $table->string('endpoint');
            $table->string('status', 30);
            $table->json('targets');
            $table->timestamps();
        });
    }

    public function down()
    {
        if (\Illuminate\Support\Facades\DB::table('booking_promotion_snapshots')->where('status', '!=', 'restored')->exists()) {
            throw new RuntimeException('Restore outstanding WordPress snapshots before dropping promotion storage.');
        }
        Schema::dropIfExists('booking_promotion_snapshots');
        Schema::dropIfExists('booking_promotions');
    }
}
