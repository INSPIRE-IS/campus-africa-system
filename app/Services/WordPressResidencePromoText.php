<?php

namespace App\Services;

use App\Models\BookingPromotion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class WordPressResidencePromoText
{
    public function statePath(): string
    {
        $campaign = (string) config('wp_residence_promo_text.campaign');
        if (!preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/', $campaign)) {
            throw new RuntimeException('Invalid residence promo text campaign key.');
        }

        return 'wordpress-promotions/residence-text-' . $campaign . '.json';
    }

    public function state(): ?array
    {
        $disk = Storage::disk('local');
        $path = $this->statePath();

        if (!$disk->exists($path)) {
            return null;
        }

        $state = json_decode($disk->get($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($state) || !isset($state['status'], $state['starts_at'], $state['ends_at'], $state['endpoint'])
            || empty($state['targets']) || !is_array($state['targets'])) {
            throw new RuntimeException('Invalid residence promo text snapshot.');
        }

        return $state;
    }

    public function window(): array
    {
        $timezone = config('wp_residence_promo_text.timezone');
        $start = CarbonImmutable::parse(config('wp_residence_promo_text.starts_at'), $timezone);
        $end = CarbonImmutable::parse(config('wp_residence_promo_text.ends_at'), $timezone);
        if ($end->lte($start)) {
            throw new RuntimeException('The residence promo text must end after it starts.');
        }

        return [$start, $end];
    }

    public function preview(?int $residenceId = null, ?array $settings = null): array
    {
        $settings = $settings ?? config('wp_residence_promo_text');
        $residences = $settings['residences'];
        $message = trim((string) $settings['message']);
        if ($message === '' || !$residences) {
            throw new RuntimeException('Configure a promo message and at least one residence.');
        }
        if ($residenceId !== null && !isset($residences[$residenceId])) {
            throw new RuntimeException('The requested residence is not in the configured list.');
        }

        $targets = [];
        foreach ($residences as $id => $slug) {
            if ($residenceId !== null && (int) $id !== $residenceId) {
                continue;
            }
            $original = $this->read((int) $id, $slug);
            $targets[] = [
                'id' => (int) $id, 'slug' => $slug, 'original' => $original,
                'message' => $message, 'status' => $original === $message ? 'unchanged' : 'pending',
                'attempted' => false,
            ];
        }

        return $targets;
    }

    public function reconcile(bool $retire = false, ?BookingPromotion $offer = null): string
    {
        if ((!$retire && !$offer && !config('wp_residence_promo_text.enabled')) || !config('services.wordpress.writes_enabled')) {
            throw new RuntimeException('Residence promo text and WordPress writes must both be enabled.');
        }
        if ($offer && ($offer->campaign_key !== config('wp_residence_promo_text.campaign')
            || !$offer->activeAt(CarbonImmutable::now()) || empty($offer->rules['publish_text']))) {
            throw new RuntimeException('The legacy text snapshot requires its active Christmas database row.');
        }

        $state = $this->state();
        if ($state && in_array($state['status'], ['restored', 'restore_conflicts'], true)) {
            return $state['status'];
        }
        if ($state && $state['endpoint'] !== $this->endpoint()) {
            throw new RuntimeException('WordPress endpoint differs from the saved promo text snapshot.');
        }

        [$start, $end] = $state
            ? [CarbonImmutable::parse($state['starts_at']), CarbonImmutable::parse($state['ends_at'])]
            : $this->window();
        $now = CarbonImmutable::now($start->getTimezone());
        if (!$retire && $now->lt($start)) {
            return 'waiting';
        }
        // A successor may start before the end saved in the old release's snapshot.
        if ($retire || $now->gte($end)) {
            return $state ? $this->apply($state, true) : 'ended_without_activation';
        }
        if ($state && $state['status'] !== 'prepared') {
            return $state['status'];
        }
        if (!$offer && config('wp_residence_promo_text.requires_xmas_booking_fee')
            && !app(XmasBookingFeePromotion::class)->active()) {
            return 'waiting_for_booking_discount';
        }

        if (!$state) {
            $state = [
                'endpoint' => $this->endpoint(),
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $end->toIso8601String(),
                'status' => 'prepared',
                'targets' => $this->preview(null, $offer ? $offer->rules : null),
            ];
            $this->save($state);
        }

        return $this->apply($state, false);
    }

    private function apply(array $state, bool $restore): string
    {
        if ($restore && $state['status'] !== 'restoring') {
            $state['status'] = 'restoring';
            $this->save($state);
        }
        foreach ($state['targets'] as $index => $target) {
            if (!$restore && CarbonImmutable::now()->gte(CarbonImmutable::parse($state['ends_at']))) {
                return 'activation_window_ended';
            }
            if ($restore ? (!$target['attempted'] || in_array($target['status'], ['restored', 'restore_conflict'], true))
                : $target['status'] !== 'pending') {
                continue;
            }
            $current = $this->read($target['id'], $target['slug']);
            $expected = $restore ? $target['message'] : $target['original'];
            $desired = $restore ? $target['original'] : $target['message'];
            $status = $restore ? 'restored' : 'applied';

            if ($current === $desired && ($restore || $target['attempted'])) {
                // A retry after a successful write need not send another POST.
            } elseif ($current !== $expected) {
                WordPressUpdates::conflict(['post_type' => 'residences', 'id' => $target['id'],
                    'slug' => $target['slug'], 'field' => 'promo_text'], $current, $desired,
                    $restore ? 'legacy_restore' : 'legacy', config('wp_residence_promo_text.campaign'));
                $status = $restore ? 'restore_conflict' : 'activation_conflict';
                Log::warning('WordPress residence promo text changed outside the job', [
                    'residence_id' => $target['id'], 'status' => $status,
                ]);
            } else {
                $state['targets'][$index]['attempted'] = true;
                $this->save($state);
                $post = ['post_type' => 'residences', 'id' => $target['id'], 'slug' => $target['slug'], 'field' => 'promo_text'];
                $response = WordPressUpdates::send($post, $current, $desired, $restore ? 'legacy_restore' : 'legacy',
                    config('wp_residence_promo_text.campaign'), function () use ($target, $desired) {
                        return $this->request()->post($this->url($target['id']), ['acf' => ['promo_text' => $desired]]);
                    });
                if ($this->value($response, $target['id'], $target['slug']) !== $desired) {
                    throw new RuntimeException('WordPress did not confirm promo text for residence ' . $target['id'] . '.');
                }
            }

            $state['targets'][$index]['status'] = $status;
            $this->save($state);
        }

        $statuses = array_column($state['targets'], 'status');
        $state['status'] = $restore
            ? (in_array('restore_conflict', $statuses, true) ? 'restore_conflicts' : 'restored')
            : (in_array('activation_conflict', $statuses, true) ? 'activation_conflicts' : 'active');
        $this->save($state);

        return $state['status'];
    }

    private function endpoint(): string
    {
        return rtrim((string) config('services.wordpress.url'), '/');
    }

    private function url(int $id): string
    {
        return $this->endpoint() . '/residences/' . $id;
    }

    private function request()
    {
        $username = config('services.wordpress.username');
        $password = config('services.wordpress.application_password');
        if (!$this->endpoint() || !$username || !$password) {
            throw new RuntimeException('WordPress API URL or credentials are missing.');
        }

        return Http::withBasicAuth($username, $password)->acceptJson()->timeout(12);
    }

private function read(int $id, string $slug): ?string
    {
        return $this->value($this->request()->get($this->url($id), ['context' => 'edit']), $id, $slug);
    }

private function value($response, int $id, string $slug): ?string
    {
        if (!$response->successful()) {
            throw new RuntimeException("WordPress request for residence {$id} failed (HTTP {$response->status()}).");
        }
        $acf = $response->json('acf');
        if ((int) $response->json('id') !== $id || $response->json('slug') !== $slug
            || !is_array($acf) || !array_key_exists('promo_text', $acf)
            || ($acf['promo_text'] !== null && !is_string($acf['promo_text']))) {
            throw new RuntimeException("Unexpected residence or promo_text is not exposed in ACF for residence {$id}.");
        }

        return $acf['promo_text'];
    }

    private function save(array $state): void
    {
        $state['updated_at'] = CarbonImmutable::now()->toIso8601String();
        if (!Storage::disk('local')->put($this->statePath(), json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Could not save the residence promo text snapshot.');
        }
    }
}
