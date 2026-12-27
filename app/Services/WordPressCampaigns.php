<?php

namespace App\Services;

use App\Models\BookingPromotion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class WordPressCampaigns
{
    private const LEGACY = 'xmas-bonanza-2026';
    private const SNAPSHOTS = 'booking_promotion_snapshots';

    private $wordpress;
    private $legacy;
    private $pricing;

    public function __construct(WordPressBookingFeePromotionService $wordpress, WordPressResidencePromoText $legacy, BookingPromotions $pricing)
    {
        $this->wordpress = $wordpress;
        $this->legacy = $legacy;
        $this->pricing = $pricing;
    }

    public function preview(BookingPromotion $offer): array
    {
        $offer->validateRules();
        $rules = $offer->rules;
        if (empty($rules['residences'])) {
            throw new RuntimeException('Missing WordPress residence allowlist.');
        }
        $inventory = $this->wordpress->inventory($rules['residences']);
        $targets = [];
        $exceptions = $rules['room_fees'] ?? [];
        $rentals = $rules['permanent_rentals'] ?? [];

        foreach ($inventory['residences'] as $post) {
            if (!empty($rules['publish_fees'])) {
                $this->add($targets, 'residences', $post, 'booking_fee', $rules['fee']);
            }
            if (!empty($rules['publish_text'])) {
                if (empty(trim($rules['message'] ?? ''))) {
                    throw new RuntimeException('Missing promotion message.');
                }
                $this->add($targets, 'residences', $post, 'promo_text', $rules['message']);
            }
        }

        foreach ($inventory['rooms'] as $post) {
            $id = $post['id'];
            if (!empty($rules['publish_fees'])) {
                if (!array_key_exists('booking_fee_override', $post['acf'])) {
                    throw new RuntimeException("Missing override field for room {$id}.");
                }
                $override = $post['acf']['booking_fee_override'];
                // Blanks inherit the residence fee. Never convert a waiver into a charge.
                if (isset($exceptions[$id]) || ($override !== null && $override !== '' && (float) $override > 0)) {
                    $this->add($targets, 'rooms', $post, 'booking_fee_override', $exceptions[$id] ?? $rules['fee']);
                    unset($exceptions[$id]);
                }
            }

            if (isset($rentals[$id])) {
                $change = $rentals[$id];
                if ($post['slug'] !== $change['slug'] || !is_int($change['to']) || $change['to'] <= 0
                    || !in_array((string) ($post['acf']['price_from'] ?? ''), [(string) $change['from'], (string) $change['to']], true)) {
                    throw new RuntimeException("Room {$id} does not match the approved rental change.");
                }
                $this->add($targets, 'rooms', $post, 'price_from', $change['to']);
                unset($rentals[$id]);
            }
        }

        if (($exceptions && !empty($rules['publish_fees'])) || $rentals || !$targets) {
            throw new RuntimeException('Incomplete WordPress room mapping or no publication targets.');
        }

        // Publish all numeric fees before advertising them. Rent is independent
        // and a failure there must not hold up the time-limited booking fees.
        $order = ['booking_fee_override' => 1, 'booking_fee' => 2, 'promo_text' => 3, 'price_from' => 4];
        return collect($targets)->sortBy(function ($target) use ($order) {
            return $order[$target['field']];
        })->values()->all();
    }

    private function add(array &$targets, string $type, array $post, string $field, $value): void
    {
        if (!array_key_exists($field, $post['acf'])) {
            throw new RuntimeException("Missing {$field} on {$type} {$post['id']}.");
        }
        $original = $post['acf'][$field];
        if ($field === 'promo_text') {
            if ($original !== null && !is_string($original)) {
                throw new RuntimeException('Unexpected promo text format.');
            }
        } elseif (!is_numeric($original) || (float) $original <= 0) {
            throw new RuntimeException("Unexpected {$field} on {$type} {$post['id']}.");
        }
        $targets[] = [
            'post_type' => $type, 'id' => $post['id'], 'slug' => $post['slug'],
            'field' => $field, 'original_value' => $original, 'promotion_value' => $value,
            'status' => (string) $original === (string) $value ? 'unchanged' : 'pending',
        ];
    }

    public function verify(string $key): array
    {
        $snapshot = DB::table(self::SNAPSHOTS)->where('campaign_key', $key)->first();
        if (!$snapshot || $snapshot->endpoint !== config('services.wordpress.url')) {
            throw new RuntimeException('No snapshot for this campaign and endpoint.');
        }
        $targets = json_decode($snapshot->targets, true, 512, JSON_THROW_ON_ERROR);
        $slugs = [];
        foreach ($targets as $target) {
            if ($target['post_type'] === 'residences') {
                $slugs[$target['id']] = $target['slug'];
            }
        }
        $inventory = $this->wordpress->inventory($slugs);
        $differences = [];
        foreach ($targets as $target) {
            $post = collect($inventory[$target['post_type']])->firstWhere('id', $target['id']);
            $expected = in_array($snapshot->status, ['restored', 'restoring'], true) && $target['field'] !== 'price_from'
                ? $target['original_value'] : WordPressUpdates::publishedValue($target, $key);
            $field = $target['field'];
            if (!$post || $post['slug'] !== $target['slug'] || !array_key_exists($field, $post['acf'])
                || !WordPressUpdates::matches($field, $post['acf'][$field], $expected)) {
                $differences[] = [$target['id'], $field, $post['acf'][$field] ?? '(missing)', $expected];
            }
        }
        return $differences;
    }

    public function reconcile(): array
    {
        if (!config('services.wordpress.writes_enabled') || !app()->environment('production', 'testing')) {
            throw new RuntimeException('WordPress promotion writes require production and the global write switch.');
        }
        $now = CarbonImmutable::now(BookingPromotion::TIMEZONE);
        $offers = BookingPromotion::all()->keyBy('campaign_key');
        $result = [];
        $christmas = $offers->get(self::LEGACY);

        // Retire the existing shared-file snapshot before taking the next baseline.
        if ($christmas && (!$christmas->activeAt($now) || empty($christmas->rules['publish_text']))) {
            $legacy = $this->legacy->state();
            if ($legacy && $legacy['status'] !== 'restored') {
                $result[self::LEGACY] = $this->legacy->reconcile(true);
                if ($result[self::LEGACY] !== 'restored') {
                    throw new RuntimeException('Check the Xmas text snapshot for restoration conflicts.');
                }
            }
        }

        $snapshots = DB::table(self::SNAPSHOTS)->where('status', '!=', 'restored')->get();
        foreach ($snapshots as $snapshot) {
            $offer = $offers->get($snapshot->campaign_key);
            if (!$offer || !$offer->activeAt($now)) {
                $result[$snapshot->campaign_key] = $this->sync($snapshot, true);
            }
        }

        // An invalid future row must not prevent an existing campaign from restoring.
        $this->pricing->validateSchedule();
        foreach ($offers as $offer) {
            if (!$offer->activeAt(CarbonImmutable::now(BookingPromotion::TIMEZONE))) {
                continue;
            }
            $key = $offer->campaign_key;
            if ($key === self::LEGACY) {
                if (!empty($offer->rules['publish_text'])) {
                    $result[$key] = $this->legacy->reconcile(false, $offer);
                }
                continue;
            }
            if (empty($offer->rules['publish_fees']) && empty($offer->rules['publish_text'])) {
                continue;
            }

            $snapshot = DB::table(self::SNAPSHOTS)->where('campaign_key', $key)->first();
            if (!$snapshot) {
                $targets = $this->preview($offer);
                foreach ($targets as $target) {
                    if ($target['field'] === 'promo_text' && strpos((string) $target['original_value'], 'Xmas Bonanza:') === 0) {
                        throw new RuntimeException('Christmas wording still present. Verify shared storage and the WordPress cache.');
                    }
                }
                DB::table(self::SNAPSHOTS)->insert([
                    'campaign_key' => $key, 'endpoint' => config('services.wordpress.url'),
                    'targets' => json_encode($targets, JSON_THROW_ON_ERROR), 'status' => 'prepared',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $snapshot = DB::table(self::SNAPSHOTS)->where('campaign_key', $key)->first();
            }
            if ($snapshot->status === 'restored' || $snapshot->status === 'restoring') {
                throw new RuntimeException("Use a new campaign key instead of reactivating {$key}.");
            }
            $result[$key] = $snapshot->status === 'active' ? 'active' : $this->sync($snapshot, false, $offer);
        }
        return $result;
    }

    private function sync($snapshot, bool $restore, ?BookingPromotion $offer = null): string
    {
        if ($snapshot->endpoint !== config('services.wordpress.url')) {
            throw new RuntimeException('WordPress snapshot endpoint mismatch.');
        }
        $targets = json_decode($snapshot->targets, true, 512, JSON_THROW_ON_ERROR);
        $status = $restore ? 'restoring' : 'activating';
        $this->save($snapshot, $targets, $status);

        $conflicts = [];
        foreach ($targets as $index => $target) {
            if ($restore && ($target['field'] === 'price_from' || $target['status'] === 'pending')) {
                continue;
            }
            if (in_array($target['status'], ['unchanged', 'restored'], true) || (!$restore && $target['status'] === 'applied')) {
                continue;
            }
            if (!$restore && !$offer->activeAt(CarbonImmutable::now(BookingPromotion::TIMEZONE))) {
                return 'window_ended';
            }
            $current = $this->current($target);
            $expected = $restore ? WordPressUpdates::publishedValue($target, $snapshot->campaign_key) : $target['original_value'];
            $desired = $restore ? $target['original_value'] : $target['promotion_value'];
            if (!WordPressUpdates::matches($target['field'], $current, $desired)) {
                if (!WordPressUpdates::matches($target['field'], $current, $expected)) {
                    WordPressUpdates::conflict($target, $current, $desired, $restore ? 'restore' : 'campaign', $snapshot->campaign_key);
                    $conflicts[] = $target['id'] . ':' . $target['field'];
                    // Restore other rooms even if someone edited one of the fees.
                    if ($restore) {
                        continue;
                    }
                    break;
                }
                if (!$restore && !$offer->activeAt(CarbonImmutable::now(BookingPromotion::TIMEZONE))) {
                    return 'window_ended';
                }
                // Persist before POST: a timeout may follow a successful write.
                $targets[$index]['status'] = 'attempted';
                $this->save($snapshot, $targets, $status);
                $this->wordpress->publishField($target, $desired, $current, $restore ? 'restore' : 'campaign', $snapshot->campaign_key);
                Log::info('Campaign WordPress field confirmed', [
                    'campaign' => $snapshot->campaign_key, 'id' => $target['id'],
                    'field' => $target['field'], 'before' => $current, 'after' => $desired,
                ]);
            }
            $targets[$index]['status'] = $restore ? 'restored' : 'applied';
            $this->save($snapshot, $targets, $status);
        }

        if ($conflicts) {
            throw new RuntimeException('WordPress edit conflict; check these fields before retrying: ' . implode(', ', $conflicts));
        }
        $final = $restore ? 'restored' : 'active';
        $this->save($snapshot, $targets, $final);
        return $final;
    }

    private function current(array $target)
    {
        $post = $this->wordpress->readCampaignPost($target['post_type'], $target['id']);
        if ($post['slug'] !== $target['slug'] || !array_key_exists($target['field'], $post['acf'])) {
            throw new RuntimeException("Unexpected WordPress post or field: {$target['id']}.");
        }
        return $post['acf'][$target['field']];
    }

    private function save($snapshot, array $targets, string $status): void
    {
        DB::table(self::SNAPSHOTS)->where('campaign_key', $snapshot->campaign_key)->update([
            'status' => $status, 'targets' => json_encode($targets, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);
    }
}
