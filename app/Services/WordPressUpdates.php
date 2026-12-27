<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class WordPressUpdates
{
    public const TABLE = 'wordpress_updates';

    public static function encode($value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function actor(): string
    {
        if (Auth::id()) {
            return 'user:' . Auth::id();
        }
        return 'server:' . (getenv('SUDO_USER') ?: getenv('USER') ?: getenv('USERNAME') ?: 'artisan');
    }

    public static function matches(string $field, $observed, $expected): bool
    {
        if ($field === 'offline' && in_array($observed, [true, false, 1, 0, '1', '0'], true)
            && in_array($expected, [true, false, 1, 0, '1', '0'], true)) {
            return (bool) $observed === (bool) $expected;
        }
        if (in_array($field, ['price_from', 'booking_fee', 'booking_fee_override'], true)
            && is_numeric($observed) && is_numeric($expected)) {
            return (float) $observed === (float) $expected;
        }
        return $observed === $expected;
    }

    public static function entry(array $target, $before, $desired, string $source, ?string $campaign = null): array
    {
        return [
            'endpoint' => config('services.wordpress.url'), 'post_type' => $target['post_type'],
            'post_id' => $target['id'], 'slug' => $target['slug'] ?? '', 'field' => $target['field'],
            'source' => $source, 'actor' => $target['restore_actor'] ?? self::actor(), 'campaign_key' => $campaign,
            'before_value' => self::encode($before), 'requested_value' => self::encode($desired),
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    // A correction changes the live message, never the pre-campaign baseline.
    public static function publishedValue(array $target, string $key)
    {
        if ($target['field'] !== 'promo_text') {
            return $target['promotion_value'];
        }
        $edit = DB::table(self::TABLE)->where('endpoint', config('services.wordpress.url'))
            ->where('post_id', $target['id'])->where('field', 'promo_text')->where('campaign_key', $key)
            ->whereIn('source', ['manual', 'test_text', 'scheduled', 'wording_restore'])
            ->where('status', 'confirmed')->orderByDesc('id')->first();
        return $edit ? json_decode($edit->after_value, true, 512, JSON_THROW_ON_ERROR) : $target['promotion_value'];
    }

    public static function previous(array $target, ?string $campaign): ?int
    {
        return DB::table(self::TABLE)->where('endpoint', config('services.wordpress.url'))
            ->where('post_type', $target['post_type'])->where('post_id', $target['id'])
            ->where('field', $target['field'])->where('campaign_key', $campaign)
            ->whereIn('status', ['confirmed', 'unconfirmed', 'sending'])->orderByDesc('id')->value('id');
    }

    public static function conflict(array $target, $actual, $desired, string $source, ?string $campaign): void
    {
        $row = self::entry($target, $actual, $desired, $source, $campaign);
        $row['status'] = 'conflict';
        $row['restore_of'] = $target['restore_of'] ?? self::previous($target, $campaign);
        $last = DB::table(self::TABLE)->where('post_id', $target['id'])->where('field', $target['field'])
            ->where('campaign_key', $campaign)->where('endpoint', $row['endpoint'])->orderByDesc('id')->first();
        if (!$last || $last->status !== 'conflict' || $last->before_value !== $row['before_value']) {
            DB::table(self::TABLE)->insert($row);
        }
    }

    // Commit the intent before the network call. A timeout is not evidence that WP did not write.
    public static function send(array $target, $before, $desired, string $source, ?string $campaign, callable $post, ?int $scheduledId = null)
    {
        $row = self::entry($target, $before, $desired, $source, $campaign);
        $row['status'] = 'sending';
        $row['attempted_at'] = now();
        if ($scheduledId !== null) {
            $id = $scheduledId;
            if (!DB::table(self::TABLE)->where('id', $id)->where('status', 'scheduled')
                ->where('endpoint', $row['endpoint'])->where('post_id', $target['id'])->where('field', $target['field'])
                ->update(['status' => 'sending', 'attempted_at' => now(), 'updated_at' => now()])) {
                throw new RuntimeException("WordPress change {$id} is no longer scheduled.");
            }
        } else {
            if (strpos($source, 'restore') !== false) {
                $row['restore_of'] = $target['restore_of'] ?? self::previous($target, $campaign);
            }
            $id = DB::table(self::TABLE)->insertGetId($row);
        }

        $result = ['status' => 'unconfirmed'];
        try {
            $response = $post();
            $result['http_status'] = $response->status();
            $acf = $response->json('acf');
            if (is_array($acf) && array_key_exists($target['field'], $acf) && (int) $response->json('id') === (int) $target['id']) {
                $observed = $acf[$target['field']];
                $result['after_value'] = self::encode($observed);
                if ($response->successful() && self::matches($target['field'], $observed, $desired)) {
                    $result['status'] = 'confirmed';
                    $result['confirmed_at'] = now();
                }
            }
            if (!$response->successful()) {
                $result['status'] = 'failed';
            }
            if ($result['status'] !== 'confirmed') {
                $result['error'] = 'HTTP ' . $response->status() . ': field not confirmed';
            }
            return $response;
        } catch (Throwable $e) {
            // Do not store exception bodies, credentials or headers in the audit.
            $result['error'] = get_class($e);
            throw $e;
        } finally {
            DB::table(self::TABLE)->where('id', $id)->update($result + ['updated_at' => now()]);
        }
    }
}
