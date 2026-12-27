<?php

namespace Tests\Feature;

use App\Models\BookingPayment;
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
