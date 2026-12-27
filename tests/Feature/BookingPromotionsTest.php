<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\StudentsInfo;
use App\Models\BookingPromotion;
use App\Services\BookingPromotions;
use App\Services\WordPressCampaigns;
use App\Services\WordPressResidencePromoText;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class BookingPromotionsTest extends TestCase
{
    private $pricing;
    private $campaigns;
    private $offer;
    private $posts = [];
    private $writes = [];
    private $loseConfirmation = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'promotions_test',
            'database.connections.promotions_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'xmas_booking_fee.enabled' => false,
            'wp_residence_promo_text.enabled' => false,
            'services.wordpress.url' => 'https://wordpress.test/wp-json/wp/v2',
            'services.wordpress.username' => 'test',
            'services.wordpress.application_password' => 'test',
            'services.wordpress.writes_enabled' => true,
        ]);
        Storage::fake('local');
        require_once database_path('migrations/2026_12_27_064500_create_wordpress_updates_table.php');
        (new \CreateWordpressUpdatesTable())->up();
        foreach (glob(database_path('migrations/2026_12_26_*php')) as $path) {
            require_once $path;
        }
        (new \CreateBookingPromotionsTable())->up();
        (new \ScheduleDecemberBookingPromotions())->up();
        (new \ArchiveBlackFridayBookingPromotion())->up();
        $this->pricing = app(BookingPromotions::class);
        $this->campaigns = app(WordPressCampaigns::class);
        $this->offer = BookingPromotion::where('campaign_key', 'year-end-2026')->firstOrFail();
        CarbonImmutable::setTestNow('2026-12-27T00:00:00+02:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_exclusive_boundaries_room_exceptions_and_saved_christmas_amount(): void
    {
        $this->pricing->validateSchedule();
        CarbonImmutable::setTestNow('2026-12-26T21:59:59Z');
        $old = $this->pricing->quote(500, 2027, 2, 1848);
        $this->assertSame(['fee' => 350, 'campaign' => 'xmas-bonanza-2026'], $old);
        $this->assertNull($this->pricing->quote(350, 2027, 5, 1850));
        $this->assertNull($this->pricing->quote(350, 2027, 6, 1851));

        CarbonImmutable::setTestNow('2026-12-26T22:00:00Z');
        foreach ([[500, 2, 1848], [250, 9, 4180], [350, 5, 1850], [350, 6, 1851]] as [$base, $property, $room]) {
            $this->assertSame(['fee' => 200, 'campaign' => 'year-end-2026'], $this->pricing->quote($base, '2027', $property, $room));
        }
        foreach ([[5, 1849], [6, 1852]] as [$property, $room]) {
            $this->assertSame(150, $this->pricing->quote(500, 2027, $property, $room)['fee']);
        }
        $this->assertNull($this->pricing->quote(0, 2027, 5, 1850));
        $this->assertNull($this->pricing->quote(500, 2026, 2, 1848));
        $this->assertNull($this->pricing->quote(500, 2028, 2, 1848));
        $payment = new BookingPayment(['booking_fee' => $old['fee'], 'booking_fee_promotion' => $old['campaign']]);
        $this->assertSame(350, $payment->promotionalFee(200));

        CarbonImmutable::setTestNow('2027-01-06T23:59:59+02:00');
        $this->assertSame(200, $this->pricing->quote(500, 2027, 2, 1848)['fee']);
        CarbonImmutable::setTestNow('2027-01-07T00:00:00+02:00');
        $this->assertNull($this->pricing->quote(500, 2027, 2, 1848));
        $this->assertSame(350, $payment->promotionalFee(500));
    }

    public function test_room_change_uses_change_time_and_destination_not_saved_campaign(): void
    {
        $booking = new Booking(['year' => 2027, 'room_rate' => 350]);
        $payment = new BookingPayment(['booking_fee' => 350, 'booking_fee_promotion' => 'xmas-bonanza-2026']);
        $booking->setRelation('bookingPayment', $payment);
        $student = new StudentsInfo();
        $change = function ($base, $property, $room) use ($booking, $student) {
            return $this->pricing->roomChangeFee($booking, $student, $base, $property, $room);
        };

        CarbonImmutable::setTestNow('2026-12-26T23:59:59+02:00');
        $this->assertSame(350, $change(500, 2, 1843)['booking_fee']);
        $this->assertNull($change(350, 5, 1850)['booking_fee_promotion']);
        CarbonImmutable::setTestNow('2026-12-27T00:00:00+02:00');
        $payment->fill($change('500', 2, '1843'));
        $this->assertSame(200, $payment->booking_fee);
        $this->assertSame('year-end-2026', $payment->booking_fee_promotion);
        $this->assertSame(150, $change(150, 5, 1849)['booking_fee']);
        $this->assertSame(150, $change(150, 6, 1852)['booking_fee']);
        $this->assertSame(0, $change(0, 2, 1843)['booking_fee']);
        $booking->year = 2026;
        $this->assertSame(500, $change(500, 2, 1843)['booking_fee']);
        $booking->year = 2027;
        CarbonImmutable::setTestNow('2027-01-07T00:00:00+02:00');
        $payment->fill($change(500, 2, 1843));
        $this->assertSame(500, $payment->booking_fee);
        $this->assertNull($payment->booking_fee_promotion);
    }

    public function test_room_change_preserves_payment_proof_and_waivers(): void
    {
        $booking = new Booking(['year' => 2027, 'userId' => 7, 'booking_code' => 'test']);
        $payment = new BookingPayment(['booking_fee' => 350]);
        $booking->setRelation('bookingPayment', $payment);
        $student = new StudentsInfo();
        $change = function () use ($booking, $student) {
            return $this->pricing->roomChangeFee($booking, $student, 500, 2, 1843);
        };
        foreach (['fee_approved' => 1, 'rob_10_fee' => 1] as $field => $value) {
            $student->$field = $value;
            $this->assertSame([], $change());
            $student->$field = 0;
        }
        $student->rob_10_fee = 2;
        $this->assertSame([], $change());
        $payment->booking_fee = 0;
        $payment->rob_b_waived = 2;
        $this->assertSame([], $change());
        $payment->rob_b_waived = 0;
        DB::statement('CREATE TABLE online_payment (userUid INTEGER, reference TEXT, status TEXT)');
        DB::table('online_payment')->insert(['userUid' => 7, 'reference' => 'other', 'status' => 'Approved']);
        $this->assertSame(200, $change()['booking_fee']);
        $booking->booking_payment_ref = 'other';
        $this->assertSame([], $change());
    }

    public function test_black_friday_is_reference_only_even_with_old_flags_present(): void
    {
        config(['booking_promotions.black_friday_2026.enabled' => true]);
        $history = BookingPromotion::where('campaign_key', 'black-friday-2026')->firstOrFail();
        $this->assertFalse($history->enabled);
        $this->assertCount(6, $history->rules['residences']);
        $this->assertSame(250, $history->rules['fee']);
        $this->assertSame([5, 6], $history->rules['excluded_property_ids']);
        CarbonImmutable::setTestNow('2026-11-27T12:00:00+02:00');
        Http::fake();
        $this->assertNull($this->pricing->quote(500, 2027, 2, 1848));
        $this->assertSame([], $this->campaigns->reconcile());
        $this->assertSame(0, DB::table('booking_promotion_snapshots')->count());
        Http::assertNothingSent();
    }

    public function test_fixed_offer_and_direct_database_changes(): void
    {
        $this->offer->type = 'fixed_fee';
        $this->offer->rules = ['fee' => 120];
        $this->offer->save();
        $this->assertSame(120, $this->pricing->quote(500, 2027, 5, 1849)['fee']);
        $this->offer->enabled = false;
        $this->offer->save();
        $this->assertNull($this->pricing->quote(500, 2027, 5, 1849));
    }

    public function test_overlapping_dates_are_rejected_even_before_the_offer_runs(): void
    {
        $this->offer->starts_at = '2026-12-26 23:59:59';
        $this->offer->save();
        $this->expectException(RuntimeException::class);
        $this->pricing->validateSchedule();
    }

    public function test_year_end_overlay_keeps_the_baseline_and_expires_with_the_offer(): void
    {
        $this->fakeSite();
        $this->posts['residences'][1592]['acf']['promo_text'] = null;
        $this->campaigns->reconcile();
        foreach ($this->posts['residences'] as &$residence) {
            $residence['acf']['booking_fee_wording'] = "Non-refundable\n<strong>Notice</strong>";
        }
        unset($residence);
        $park = "<strong>– Small Sharing = R250</strong>\r\n– Other room types = R500\r\n– Small Sharing = R250\r\n– Other room types = R500";
        $this->posts['residences'][4130]['acf']['booking_fee_wording'] = $park;
        $special = "Non-refundable:\n- Single = R350\n- 2 Sharing = R150";
        foreach ([1633, 1639] as $id) {
            $this->posts['residences'][$id]['acf']['booking_fee_wording'] = $special;
        }
        $wording = app(\App\Services\WordPressWording::class);
        $plans = $wording->yearEnd();
        $this->assertCount(11, $plans);
        $wording->schedule($plans, 'Support', CarbonImmutable::now(), CarbonImmutable::parse($this->offer->ends_at, 'Africa/Johannesburg'), 'manual');
        $this->assertSame([], $wording->due());
        $this->assertSame(str_replace(['R250', 'R500'], 'R200', $park), $this->posts['residences'][4130]['acf']['booking_fee_wording']);
        $this->assertSame(str_replace('R350', 'R200', $special), $this->posts['residences'][1633]['acf']['booking_fee_wording']);
        $this->assertSame("Non-refundable\n<strong>Notice</strong>", $this->posts['residences'][1653]['acf']['booking_fee_wording']);
        $this->assertSame([], $this->campaigns->verify('year-end-2026'));
        $this->assertSame([], $wording->yearEnd());
        CarbonImmutable::setTestNow('2027-01-07T00:00:00+02:00');
        $this->artisan('booking:promotions', ['action' => 'reconcile'])->assertExitCode(0);
        $this->assertSame($park, $this->posts['residences'][4130]['acf']['booking_fee_wording']);
        $this->assertSame($special, $this->posts['residences'][1639]['acf']['booking_fee_wording']);
        $this->assertNull($this->posts['residences'][1592]['acf']['promo_text']);
        $this->assertSame([], $this->campaigns->verify('year-end-2026'));
        $this->assertSame(11, DB::table('wordpress_updates')->whereNotNull('restore_of')
            ->whereIn('field', ['promo_text', 'booking_fee_wording'])->where('status', 'confirmed')->count());
    }

    public function test_a_temporary_test_preserves_null_and_records_the_linked_restore(): void
    {
        $this->fakeSite();
        $this->posts['residences'][1592]['acf']['booking_fee_wording'] = null;
        $wording = app(\App\Services\WordPressWording::class);
        $plan = $wording->plan($this->posts['residences'][1592], 'booking_fee_wording', '');
        $now = CarbonImmutable::now('Africa/Johannesburg');
        $ids = $wording->schedule([$plan], 'Admin', $now->addMinute(), $now->addMinutes(2), 'test_text');
        $this->assertSame([], $wording->due());
        $this->assertCount(0, $this->writes);
        CarbonImmutable::setTestNow($now->addMinute());
        $this->assertSame([], $wording->due());
        $update = DB::table('wordpress_updates')->where('id', $ids[0])->first();
        $this->assertSame('null', $update->before_value);
        $this->assertSame('""', $update->after_value);
        $this->assertSame('confirmed', $update->status);
        CarbonImmutable::setTestNow($now->addMinutes(2));
        $this->assertSame([], $wording->due());
        $this->assertSame('null', DB::table('wordpress_updates')->where('restore_of', $ids[0])->value('after_value'));
        $this->assertNull($this->posts['residences'][1592]['acf']['booking_fee_wording']);
        $wording->due();
        $this->assertCount(2, $this->writes);
    }

    public function test_manual_restore_does_not_overwrite_later_wordpress_edits(): void
    {
        $this->fakeSite();
        $wording = app(\App\Services\WordPressWording::class);
        $this->posts['residences'][1592]['acf']['booking_fee_wording'] = 'Original';
        $plan = $wording->plan($this->posts['residences'][1592], 'booking_fee_wording', 'Temporary');
        $now = CarbonImmutable::now('Africa/Johannesburg');
        $ids = $wording->schedule([$plan], 'Admin', $now, null, 'manual');
        $this->assertSame([], $wording->due());
        $wording->restore($ids[0], 'Admin', $now);
        $this->posts['residences'][1592]['acf']['booking_fee_wording'] = 'Edited by staff';
        $this->assertCount(1, $wording->due());
        $this->assertSame('conflict', DB::table('wordpress_updates')->where('restore_of', $ids[0])->value('status'));
        $this->assertSame('Edited by staff', $this->posts['residences'][1592]['acf']['booking_fee_wording']);
        $this->assertCount(1, $this->writes);
    }

    public function test_server_preview_needs_approval_and_a_changed_input_invalidates_the_code(): void
    {
        $this->fakeSite();
        $this->posts['residences'][1592]['acf']['booking_fee_wording'] = 'Before';
        $options = ['--residence' => '1592', '--field' => 'booking_fee_wording', '--value' => 'Test',
            '--restore-at' => '2026-12-27 01:00', '--test' => true];
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('wordpress:updates', ['action' => 'preview'] + $options));
        $this->assertSame(1, preg_match('/--confirm=([a-f0-9]{16})/', \Illuminate\Support\Facades\Artisan::output(), $matches));
        $this->assertSame([], $this->writes);
        $this->assertSame(0, DB::table('wordpress_updates')->count());
        $options += ['--confirm' => $matches[1], '--by' => 'Support'];
        $this->posts['residences'][1592]['acf']['booking_fee_wording'] = 'Changed externally';
        $this->artisan('wordpress:updates', ['action' => 'apply'] + $options)->assertExitCode(1);
        $this->assertSame([], $this->writes);
        $this->posts['residences'][1592]['acf']['booking_fee_wording'] = 'Before';
        $this->artisan('wordpress:updates', ['action' => 'apply'] + $options)->assertExitCode(0);
        $this->assertSame('Test', $this->posts['residences'][1592]['acf']['booking_fee_wording']);
        $this->artisan('wordpress:updates', ['action' => 'history'])->assertExitCode(0);
        $this->artisan('wordpress:updates', ['action' => 'show', '--id' => 1])->assertExitCode(0);
        $this->artisan('wordpress:updates', ['action' => 'restore', '--id' => 1, '--confirm' => '1', '--by' => 'Jason'])->assertExitCode(0);
        $this->assertSame('Before', $this->posts['residences'][1592]['acf']['booking_fee_wording']);
        $this->assertStringContainsString('Jason', DB::table('wordpress_updates')->where('restore_of', 1)->value('actor'));
    }

    public function test_missed_window_never_posts_and_a_later_edit_blocks_a_scheduled_write(): void
    {
        $this->fakeSite();
        $wording = app(\App\Services\WordPressWording::class);
        $now = CarbonImmutable::now('Africa/Johannesburg');
        $residence = &$this->posts['residences'][1592];
        $residence['acf']['booking_fee_wording'] = 'Before';
        $plan = $wording->plan($residence, 'booking_fee_wording', 'Temporary');
        $ids = $wording->schedule([$plan], 'Support', $now, $now->addMinute(), 'scheduled');
        CarbonImmutable::setTestNow($now->addMinutes(2));
        $this->assertSame([], $wording->due());
        $this->assertSame('expired', DB::table('wordpress_updates')->where('id', $ids[0])->value('status'));
        $ids = $wording->schedule([$plan], 'Support', $now, null, 'scheduled');
        $residence['acf']['booking_fee_wording'] = 'Later edit';
        $this->assertCount(1, $wording->due());
        $this->assertSame('conflict', DB::table('wordpress_updates')->where('id', $ids[0])->value('status'));
        $this->assertSame([], $this->writes);
    }

    public function test_lost_text_confirmation_is_checked_before_restoration_without_repeating_the_write(): void
    {
        $this->fakeSite();
        $post = &$this->posts['residences'][1592];
        $post['acf']['booking_fee_wording'] = 'Before';
        $wording = app(\App\Services\WordPressWording::class);
        $plan = $wording->plan($post, 'booking_fee_wording', 'Temporary');
        $now = CarbonImmutable::now('Africa/Johannesburg');
        $ids = $wording->schedule([$plan], 'Support', $now, $now->addMinute(), 'test_text');
        $this->loseConfirmation = true;
        $this->assertCount(1, $wording->due());
        $this->assertSame('unconfirmed', DB::table('wordpress_updates')->where('id', $ids[0])->value('status'));
        $this->assertSame([], $wording->due());
        $this->assertSame('confirmed', DB::table('wordpress_updates')->where('id', $ids[0])->value('status'));
        $this->assertCount(1, $this->writes);
        CarbonImmutable::setTestNow($now->addMinutes(2));
        $this->assertSame([], $wording->due());
        $this->assertSame('Before', $post['acf']['booking_fee_wording']);
        $this->assertCount(2, $this->writes);
    }

    private function fakeSite(): void
    {
        foreach ($this->offer->rules['residences'] as $id => $slug) {
            $this->posts['residences'][$id] = ['id' => $id, 'slug' => $slug,
                'acf' => ['booking_fee' => 500, 'promo_text' => '']];
        }
        foreach ([1849 => '150', 1852 => '150', 1850 => '350', 1851 => '350', 4180 => '250', 1848 => '', 1847 => '', 1843 => ''] as $id => $value) {
            $rent = $this->offer->rules['permanent_rentals'][$id] ?? [];
            $this->posts['rooms'][$id] = ['id' => $id, 'slug' => $rent['slug'] ?? "room-{$id}",
                'acf' => ['residence' => 1592, 'booking_fee_override' => $value, 'price_from' => $rent['from'] ?? 5600]];
        }
        Http::fake(function (Request $request) {
            $this->assertSame('wordpress.test', parse_url($request->url(), PHP_URL_HOST));
            $parts = explode('/', parse_url($request->url(), PHP_URL_PATH));
            $last = array_pop($parts);
            if (!is_numeric($last)) {
                return Http::response(array_values($this->posts[$last]));
            }
            $type = array_pop($parts);
            if ($request->method() === 'POST') {
                $this->writes[] = $last;
                $this->posts[$type][$last]['acf'] = array_replace($this->posts[$type][$last]['acf'], $request['acf']);
                if ($this->loseConfirmation) {
                    $this->loseConfirmation = false;
                    // Remote write succeeded but the ACF response was incomplete.
                    return Http::response(['id' => (int) $last, 'acf' => []]);
                }
            }
            return Http::response($this->posts[$type][$last]);
        });
    }

    public function test_preview_cutover_idempotency_and_restore_keep_permanent_rentals(): void
    {
        $this->fakeSite();
        CarbonImmutable::setTestNow('2026-12-26T23:59:59+02:00');
        $this->artisan('booking:promotions', ['action' => 'dry-run', '--campaign' => 'year-end-2026'])->assertExitCode(0);
        $this->assertSame([], $this->writes);
        $this->assertSame(0, DB::table('booking_promotion_snapshots')->count());
        $this->campaigns->reconcile();
        $this->assertSame('active', app(WordPressResidencePromoText::class)->state()['status']);
        CarbonImmutable::setTestNow('2026-12-27T00:00:00+02:00');
        $this->assertSame('active', $this->campaigns->reconcile()['year-end-2026']);
        $this->assertSame('restored', app(WordPressResidencePromoText::class)->state()['status']);
        $this->assertSame([], $this->campaigns->verify('year-end-2026'));
        $count = count($this->writes);
        $this->campaigns->reconcile();
        $this->assertCount($count, $this->writes);
        $this->assertSame(200, $this->posts['residences'][1592]['acf']['booking_fee']);
        $this->assertSame('200', $this->posts['rooms'][1851]['acf']['booking_fee_override']);
        $this->assertSame('150', $this->posts['rooms'][1849]['acf']['booking_fee_override']);
        $this->assertSame('', $this->posts['rooms'][1848]['acf']['booking_fee_override']);
        $this->assertSame(6890, $this->posts['rooms'][1848]['acf']['price_from']);
        $this->assertSame(5990, $this->posts['rooms'][1847]['acf']['price_from']);
        $this->assertSame(5970, $this->posts['rooms'][1843]['acf']['price_from']);
        $base = BookingPromotions::standardFees(json_decode(json_encode(array_values($this->posts['rooms']))), 'booking_fee_override');
        $this->assertSame('350', collect($base)->firstWhere('id', 1851)->acf->booking_fee_override);
        CarbonImmutable::setTestNow('2027-01-07T00:00:00+02:00');
        $this->assertSame('restored', $this->campaigns->reconcile()['year-end-2026']);
        $this->assertSame(500, $this->posts['residences'][1592]['acf']['booking_fee']);
        $this->assertSame('', $this->posts['residences'][1592]['acf']['promo_text']);
        $this->assertSame('250', $this->posts['rooms'][4180]['acf']['booking_fee_override']);
        $this->assertSame(6890, $this->posts['rooms'][1848]['acf']['price_from']);
        $this->assertSame([], $this->campaigns->verify('year-end-2026'));
        $this->assertSame([], $this->campaigns->reconcile());
    }

    public function test_early_disable_restores_without_overwriting_manual_edits(): void
    {
        $this->fakeSite();
        $this->campaigns->reconcile();
        $this->offer->enabled = false;
        $this->offer->save();
        $this->posts['rooms'][4180]['acf']['booking_fee_override'] = '275';
        $this->assertCount(1, $this->campaigns->verify('year-end-2026'));
        try {
            $this->campaigns->reconcile();
            $this->fail('The edited override must be preserved.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('conflict', $e->getMessage());
        }
        $this->assertSame('275', $this->posts['rooms'][4180]['acf']['booking_fee_override']);
        $this->assertSame(500, $this->posts['residences'][1592]['acf']['booking_fee']);
    }

    public function test_retry_recovers_after_a_lost_confirmation_without_losing_the_baseline(): void
    {
        $this->fakeSite();
        $this->loseConfirmation = true;
        try {
            $this->campaigns->reconcile();
            $this->fail('Expected a failed write confirmation.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('confirm', $error->getMessage());
        }
        $this->assertSame('activating', DB::table('booking_promotion_snapshots')->value('status'));
        $first = $this->writes[0];
        $this->assertSame('active', $this->campaigns->reconcile()['year-end-2026']);
        $this->assertSame(1, array_count_values($this->writes)[$first]);
        $this->offer->enabled = false;
        $this->offer->save();
        $this->assertSame('restored', $this->campaigns->reconcile()['year-end-2026']);
        $this->assertSame('350', $this->posts['rooms'][1850]['acf']['booking_fee_override']);
    }

    public function test_inventory_mismatch_prevents_partial_publication(): void
    {
        $this->fakeSite();
        $this->posts['rooms'][1848]['acf']['price_from'] = 7500;
        try {
            $this->campaigns->reconcile();
            $this->fail('Do not silently replace an unexpected rental.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('rental', $error->getMessage());
        }
        $this->assertSame([], $this->writes);
        $this->assertSame(0, DB::table('booking_promotion_snapshots')->count());
    }

    public function test_legacy_snapshot_can_be_retired_early_without_reactivating_christmas(): void
    {
        $this->fakeSite();
        CarbonImmutable::setTestNow('2026-12-26T22:00:00+02:00');
        $this->campaigns->reconcile();
        $this->offer->enabled = false;
        $this->offer->save();
        CarbonImmutable::setTestNow('2026-12-27T00:00:00+02:00');
        $this->assertSame('restored', $this->campaigns->reconcile()['xmas-bonanza-2026']);
        $this->assertSame('', $this->posts['residences'][1592]['acf']['promo_text']);
        $this->assertNull($this->pricing->quote(500, 2027, 2, 1848));
        $this->assertSame([], $this->campaigns->reconcile());
    }

    public function test_global_switch_blocks_all_remote_writes(): void
    {
        config(['services.wordpress.writes_enabled' => false]);
        Http::fake();
        $this->expectException(RuntimeException::class);
        $this->campaigns->reconcile();
    }
}
