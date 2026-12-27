<?php

namespace App\Services;

use App\Models\BookingPromotion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class WordPressWording
{
    private $site;

    public function __construct(WordPressBookingFeePromotionService $site)
    {
        $this->site = $site;
    }

    // The year-end correction is opt-in. Never infer amounts from the residence name.
    public function yearEnd(?int $only = null): array
    {
        $offer = BookingPromotion::where('campaign_key', 'year-end-2026')->firstOrFail();
        if (!$offer->activeAt(CarbonImmutable::now(BookingPromotion::TIMEZONE))) {
            throw new RuntimeException('The year-end offer is not active.');
        }
        $snapshot = DB::table('booking_promotion_snapshots')->where('campaign_key', $offer->campaign_key)
            ->where('endpoint', config('services.wordpress.url'))->where('status', 'active')->first();
        if (!$snapshot) {
            throw new RuntimeException('Verify the active year-end snapshot first.');
        }
        $targets = json_decode($snapshot->targets, true, 512, JSON_THROW_ON_ERROR);
        $rows = [];
        foreach ($targets as $target) {
            $id = (int) $target['id'];
            if ($target['field'] !== 'promo_text' || ($only !== null && $only !== $id)) {
                continue;
            }
            $post = $this->site->readCampaignPost('residences', $id);
            if ($post['slug'] !== $target['slug'] || (int) ($post['acf']['booking_fee'] ?? 0) !== 200) {
                throw new RuntimeException("Unexpected residence or base price on {$id}.");
            }

            $message = 'New 2027 bookings: R200 booking fee from 27 December to 6 January.';
            if (in_array($id, [1633, 1639], true)) {
                $message = 'New 2027 bookings: R200 single, R150 two-sharing. 27 December to 6 January.';
            }
            $current = $post['acf']['promo_text'] ?? null;
            if ($current !== $target['promotion_value'] && $current !== $message) {
                throw new RuntimeException("Unexpected promo text on {$id}; review before replacing it.");
            }
            if ($current !== $message) {
                $rows[] = $this->plan($post, 'promo_text', $message, $offer->campaign_key);
            }

            // Only these three residence pages have a hand-written rate list.
            if (!in_array($id, [4130, 1633, 1639], true)) {
                continue;
            }
            $original = $post['acf']['booking_fee_wording'] ?? null;
            if (!is_string($original)) {
                throw new RuntimeException("Missing Booking Fee Wording on {$id}.");
            }
            $from = $id === 4130 ? [250 => 200, 500 => 200] : [350 => 200];
            $new = $original;
            foreach ($from as $amount => $replacement) {
                // Only replace the amount on a known line. Preserve HTML, line endings and notices.
                $labels = [250 => 'Small Sharing', 500 => 'Other room types', 350 => 'Single'];
                $pattern = '~(' . $labels[$amount] . '\s*=\s*R)' . $amount . '(?![\d.,])~iu';
                $new = preg_replace_callback($pattern, function ($matches) use ($replacement) {
                    return $matches[1] . $replacement;
                }, $new, -1, $count);
                if (!$count && !preg_match(str_replace((string) $amount, (string) $replacement, $pattern), $new)) {
                    throw new RuntimeException("Unexpected fee list on {$id}. Check the raw field before writing.");
                }
            }
            if ($id === 4130) {
                // Some copies repeat the two bold amounts as plain text below the notice.
                // Remove only the redundant pair when both bold lines are still present.
                if (preg_match('~<strong>[^<]*Small Sharing\s*=\s*R200</strong>~iu', $new)
                    && preg_match('~<strong>[^<]*Other room types\s*=\s*R200</strong>~iu', $new)) {
                    $new = preg_replace('~^[\h–-]*Small Sharing\s*=\s*R200\h*\R\s*[–-]\h*Other room types\s*=\s*R200\h*(?:\R|$)~imu', '', $new);
                }
            }
            if ($new !== $original) {
                $rows[] = $this->plan($post, 'booking_fee_wording', $new, $offer->campaign_key);
            }
        }
        if ($only && !in_array($only, array_keys($offer->rules['residences']), true)) {
            throw new RuntimeException('Unknown residence in this campaign.');
        }
        return $rows;
    }

    public function plan(array $post, string $field, $desired, ?string $key = null): array
    {
        if (!in_array($field, ['booking_fee_wording', 'promo_text'], true) || !array_key_exists($field, $post['acf'])
            || empty($post['slug']) || (!is_string($post['acf'][$field]) && $post['acf'][$field] !== null)
            || (!is_string($desired) && $desired !== null)) {
            throw new RuntimeException('Use an exposed residence text field with a string or JSON null.');
        }
        if ($post['acf'][$field] === $desired) {
            throw new RuntimeException('This value is already in WordPress.');
        }
        $target = ['post_type' => 'residences', 'id' => $post['id'], 'slug' => $post['slug'], 'field' => $field];
        return WordPressUpdates::entry($target, $post['acf'][$field], $desired, 'manual', $key);
    }

    public function checkOwnership(int $post, string $field): void
    {
        if ($field !== 'promo_text') {
            return;
        }
        foreach (DB::table('booking_promotion_snapshots')->where('status', '!=', 'restored')->get() as $state) {
            foreach (json_decode($state->targets, true, 512, JSON_THROW_ON_ERROR) as $target) {
                if ($target['field'] === $field && (int) $target['id'] === $post) {
                    throw new RuntimeException('This message belongs to a live campaign. Use the approved preset.');
                }
            }
        }
    }

    public function cancel(int $id, string $actor): void
    {
        $changed = DB::table(WordPressUpdates::TABLE)->where('id', $id)->where('status', 'scheduled')
            ->where('endpoint', config('services.wordpress.url'))
            ->update(['status' => 'cancelled', 'error' => 'Cancelled by ' . $actor, 'updated_at' => now()]);
        if (!$changed) {
            throw new RuntimeException('Only a pending edit can be cancelled.');
        }
    }

    public function schedule(array $plans, string $actor, CarbonImmutable $start, ?CarbonImmutable $end, string $source): array
    {
        $this->guard();
        if ($end && ($end->lte($start) || $end->lte(CarbonImmutable::now()))) {
            throw new RuntimeException('Restoration must be after activation and in the future.');
        }
        return DB::transaction(function () use ($plans, $actor, $start, $end, $source) {
            $ids = [];
            foreach ($plans as $plan) {
                $open = DB::table(WordPressUpdates::TABLE)->where('endpoint', $plan['endpoint'])
                    ->where('post_id', $plan['post_id'])->where('field', $plan['field'])
                    ->whereIn('status', ['scheduled', 'sending', 'unconfirmed'])->exists();
                if ($open) {
                    throw new RuntimeException("Resolve the pending edit for {$plan['post_id']} {$plan['field']} first.");
                }
                $plan['source'] = $source;
                $plan['actor'] = $actor . ' via ' . WordPressUpdates::actor();
                $plan['status'] = 'scheduled';
                $plan['apply_at'] = $start->toDateTimeString();
                $plan['restore_at'] = $end ? $end->toDateTimeString() : null;
                $ids[] = DB::table(WordPressUpdates::TABLE)->insertGetId($plan);
            }
            return $ids;
        });
    }

    public function restore(int $id, string $actor, CarbonImmutable $when): int
    {
        $this->guard();
        $row = DB::table(WordPressUpdates::TABLE)->where('id', $id)->where('endpoint', config('services.wordpress.url'))
            ->whereIn('field', ['promo_text', 'booking_fee_wording'])->where('status', 'confirmed')
            ->whereIn('source', ['manual', 'scheduled', 'test_text'])->first();
        if (!$row || $row->restore_of || $this->restored($row)) {
            throw new RuntimeException('Select a confirmed manual text edit not already restored.');
        }
        if ($row->campaign_key && $row->field === 'promo_text') {
            $offer = BookingPromotion::where('campaign_key', $row->campaign_key)->firstOrFail();
            if (!$offer->activeAt($when)) {
                throw new RuntimeException('Campaign expiry restores the original baseline, not expired promotion text.');
            }
        }
        DB::table(WordPressUpdates::TABLE)->where('id', $id)->update([
            'restore_at' => $when->toDateTimeString(), 'updated_at' => now(),
            'restore_actor' => $actor . ' via ' . WordPressUpdates::actor(),
        ]);
        return $id;
    }

    private function restored($row): bool
    {
        return DB::table(WordPressUpdates::TABLE)->where('restore_of', $row->id)
            ->whereIn('status', ['confirmed', 'sending', 'unconfirmed', 'conflict', 'failed', 'already_original'])->exists();
    }

    private function guard(): void
    {
        if (!app()->environment('production', 'testing') || !config('services.wordpress.writes_enabled')) {
            throw new RuntimeException('WordPress writes require production and the global write switch.');
        }
    }

    public function due(?array $ids = null): array
    {
        $this->guard();
        $now = CarbonImmutable::now(BookingPromotion::TIMEZONE);
        // A lost POST response must not make the January handoff treat our copy as an outside edit.
        $issues = $this->checkUnconfirmed($ids);
        $rows = DB::table(WordPressUpdates::TABLE)->where('endpoint', config('services.wordpress.url'))
            ->when($ids !== null, function ($query) use ($ids) {
                $query->whereIn('id', $ids);
            })
            ->whereIn('source', ['manual', 'test_text', 'scheduled'])
            ->where(function ($query) use ($now) {
                $query->where(function ($q) use ($now) {
                    $q->where('status', 'scheduled')->where('apply_at', '<=', $now);
                })->orWhere(function ($q) use ($now) {
                    $q->whereIn('status', ['confirmed', 'unconfirmed', 'sending'])->where('restore_at', '<=', $now);
                });
            })->orderBy('id')->get();

        foreach ($rows as $row) {
            try {
                $restore = $row->status !== 'scheduled';
                $offer = $row->campaign_key ? BookingPromotion::where('campaign_key', $row->campaign_key)->first() : null;
                $expired = $row->campaign_key && (!$offer || !$offer->activeAt(CarbonImmutable::now(BookingPromotion::TIMEZONE)));
                if (!$restore && ($expired || ($row->restore_at && $row->restore_at <= $now->toDateTimeString()))) {
                    $this->mark($row->id, 'expired');
                    continue;
                }
                if ($restore && ($this->restored($row) || ($expired && $row->field === 'promo_text'))) {
                    // Campaign reconciliation owns the final pre-promotion baseline.
                    continue;
                }
                $this->execute($row, $restore);
            } catch (Throwable $e) {
                report($e);
                $issues[$row->id] = $e->getMessage();
            }
        }
        return $issues;
    }

    private function checkUnconfirmed(?array $ids): array
    {
        $issues = [];
        $rows = DB::table(WordPressUpdates::TABLE)->where('endpoint', config('services.wordpress.url'))
            ->whereIn('source', ['manual', 'scheduled', 'test_text', 'wording_restore'])
            ->whereIn('status', ['unconfirmed', 'sending'])
            ->when($ids !== null, function ($query) use ($ids) {
                $query->whereIn('id', $ids);
            })->get();
        foreach ($rows as $row) {
            try {
                $post = $this->site->readCampaignPost('residences', $row->post_id);
                if ($post['slug'] !== $row->slug || !array_key_exists($row->field, $post['acf'])) {
                    throw new RuntimeException('Could not verify post identity or field.');
                }
                $observed = WordPressUpdates::encode($post['acf'][$row->field]);
                $confirmed = $observed === $row->requested_value;
                $status = $confirmed ? 'confirmed' : ($observed === $row->before_value ? 'failed' : 'conflict');
                DB::table(WordPressUpdates::TABLE)->where('id', $row->id)->update([
                    'status' => $status, 'after_value' => $observed, 'updated_at' => now(),
                    'confirmed_at' => $confirmed ? now() : null, 'error' => 'Checked by GET after missing confirmation',
                ]);
                if (!$confirmed) {
                    $issues[$row->id] = 'Check history before retrying: ' . $status;
                }
            } catch (Throwable $e) {
                report($e);
                $issues[$row->id] = $e->getMessage();
            }
        }
        return $issues;
    }

    private function execute($row, bool $restore): void
    {
        if (!$row->campaign_key) {
            $this->checkOwnership($row->post_id, $row->field);
        }
        $target = ['post_type' => 'residences', 'id' => (int) $row->post_id, 'slug' => $row->slug, 'field' => $row->field];
        if ($restore) {
            $target['restore_of'] = $row->id;
            $target['restore_actor'] = $row->restore_actor;
        }
        $post = $this->site->readCampaignPost('residences', $row->post_id);
        if ($post['slug'] !== $row->slug || !array_key_exists($row->field, $post['acf'])) {
            throw new RuntimeException("Unexpected residence or missing field on {$row->post_id}.");
        }
        $current = $post['acf'][$row->field];
        $expected = json_decode($restore ? $row->requested_value : $row->before_value, true, 512, JSON_THROW_ON_ERROR);
        $desired = json_decode($restore ? $row->before_value : $row->requested_value, true, 512, JSON_THROW_ON_ERROR);
        if ($current !== $expected) {
            if ($restore && $current === $desired) {
                $data = WordPressUpdates::entry($target, $current, $desired, 'wording_restore', $row->campaign_key);
                DB::table(WordPressUpdates::TABLE)->insert($data + [
                    'status' => 'already_original', 'after_value' => WordPressUpdates::encode($current), 'restore_of' => $row->id,
                ]);
                return;
            }
            if (!$restore) {
                DB::table(WordPressUpdates::TABLE)->where('id', $row->id)->update([
                    'status' => 'conflict', 'after_value' => WordPressUpdates::encode($current), 'updated_at' => now(),
                ]);
            } else {
                WordPressUpdates::conflict($target, $current, $desired, 'wording_restore', $row->campaign_key);
            }
            throw new RuntimeException("Edit conflict: {$row->post_id} {$row->field}. WordPress was not overwritten.");
        }

        $this->site->publishField($target, $desired, $current, $restore ? 'wording_restore' : $row->source,
            $row->campaign_key, $restore ? null : $row->id);
    }

    private function mark(int $id, string $status): void
    {
        DB::table(WordPressUpdates::TABLE)->where('id', $id)->where('status', 'scheduled')
            ->update(['status' => $status, 'updated_at' => now()]);
    }
}
