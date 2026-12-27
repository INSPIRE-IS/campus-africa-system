<?php

namespace Tests\Feature;

use App\Services\WordPressResidencePromoText;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WordPressResidencePromoTextTest extends TestCase
{
    use \Tests\UsesWordPressAudit;
    private $values = [1592 => 'Previous wording', 1623 => ''];
    private $slugs = [1592 => '49-jorissen', 1623 => '80-jorissen'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateWordPressAudit();
        Storage::fake('local');
        config([
            'services.wordpress.url' => 'https://wordpress.test/wp-json/wp/v2',
            'services.wordpress.username' => 'test',
            'services.wordpress.application_password' => 'test',
            'services.wordpress.writes_enabled' => true,
            'wp_residence_promo_text.enabled' => true,
            'wp_residence_promo_text.residences' => $this->slugs,
            'wp_residence_promo_text.message' => 'New promo text',
            'xmas_booking_fee.enabled' => true,
        ]);

        Http::fake(['https://wordpress.test/wp-json/wp/v2/residences/*' => function (Request $request) {
            $id = (int) basename(parse_url($request->url(), PHP_URL_PATH));
            if ($request->method() === 'POST') {
                $this->assertSame(['acf' => ['promo_text' => $request['acf']['promo_text']]], $request->data());
                $this->values[$id] = $request['acf']['promo_text'];
            }

            return Http::response(['id' => $id, 'slug' => $this->slugs[$id], 'acf' => ['promo_text' => $this->values[$id]]]);
        }]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_preview_reads_only_one_residence_even_with_writes_disabled(): void
    {
        config(['wp_residence_promo_text.enabled' => false, 'services.wordpress.writes_enabled' => false]);
        $this->artisan('wordpress:residence-promo-text', ['action' => 'dry-run', '--residence' => '1623'])
            ->assertExitCode(0);
        Http::assertSentCount(1);
        Http::assertNotSent(function (Request $request) {
            return $request->method() !== 'GET';
        });
        Storage::disk('local')->assertMissing(app(WordPressResidencePromoText::class)->statePath());
    }

    public function test_activation_and_restoration_are_idempotent_and_only_write_promo_text(): void
    {
        $promo = app(WordPressResidencePromoText::class);
        CarbonImmutable::setTestNow('2026-12-17T23:59:59+02:00');
        $this->assertSame('waiting', $promo->reconcile());
        Http::assertNothingSent();

        CarbonImmutable::setTestNow('2026-12-18T00:00:00+02:00');
        $this->assertSame('active', $promo->reconcile());
        $this->assertSame([1592 => 'New promo text', 1623 => 'New promo text'], $this->values);
        $this->assertSame('active', $promo->reconcile());
        Http::assertSentCount(6);

        CarbonImmutable::setTestNow('2026-12-28T00:00:00+02:00');
        config(['xmas_booking_fee.enabled' => false, 'wp_residence_promo_text.residences' => []]);
        $this->assertSame('restored', $promo->reconcile());
        $this->assertSame([1592 => 'Previous wording', 1623 => ''], $this->values);
        $this->assertSame('restored', $promo->reconcile());
        Http::assertSentCount(10);
    }

    public function test_restore_does_not_overwrite_an_edit(): void
    {
        $promo = app(WordPressResidencePromoText::class);
        CarbonImmutable::setTestNow('2026-12-18T00:00:00+02:00');
        $this->assertSame('active', $promo->reconcile());
        $this->values[1592] = 'Editor changed the wording';

        CarbonImmutable::setTestNow('2026-12-28T00:00:00+02:00');
        $this->assertSame('restore_conflicts', $promo->reconcile());
        $this->assertSame([1592 => 'Editor changed the wording', 1623 => ''], $this->values);
    }

    public function test_activation_waits_for_the_booking_discount_and_write_flags(): void
    {
        CarbonImmutable::setTestNow('2026-12-18T00:00:00+02:00');
        config(['xmas_booking_fee.enabled' => false]);
        $promo = app(WordPressResidencePromoText::class);
        $this->assertSame('waiting_for_booking_discount', $promo->reconcile());

        config(['services.wordpress.writes_enabled' => false]);
        $this->artisan('wordpress:residence-promo-text', ['action' => 'reconcile'])->assertExitCode(1);
        Http::assertNothingSent();
    }
}
