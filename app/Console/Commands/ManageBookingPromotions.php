<?php

namespace App\Console\Commands;

use App\Models\BookingPromotion;
use App\Services\BookingPromotions;
use App\Services\WordPressCampaigns;
use App\Services\WordPressResidencePromoText;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class ManageBookingPromotions extends Command
{
    protected $signature = 'booking:promotions {action=status : status, dry-run, verify or reconcile}
        {--campaign= : Preview one campaign by key}
        {--fee=500 : Normal fee for preview}
        {--property=2 : Local property ID}
        {--room=1848 : WordPress room ID for preview}';

    protected $description = 'Inspect booking campaigns or synchronize WordPress against the current South African time';

    public function handle(BookingPromotions $pricing, WordPressCampaigns $wordpress): int
    {
        $action = $this->argument('action');
        $lock = null;
        try {
            if ($action === 'reconcile') {
                $lock = Cache::lock('booking:promotions:wordpress', 900);
                if (!$lock->get()) {
                    $this->warn('Another promotion job is running.');
                    return 1;
                }
                // Share the same lock and scheduler. Wording errors cannot block fee restoration.
                $issues = [];
                try {
                    $issues = app(\App\Services\WordPressWording::class)->due();
                } catch (Throwable $failure) {
                    report($failure);
                    $issues['queue'] = $failure->getMessage();
                }
                foreach ($issues as $id => $message) {
                    $this->error("Wording #{$id}: {$message}");
                }
                foreach ($wordpress->reconcile() as $key => $status) {
                    $this->line("{$key}: {$status}");
                }
                return $issues ? 1 : 0;
            }
            if ($action === 'verify') {
                $differences = $wordpress->verify((string) $this->option('campaign'));
                if ($differences) {
                    $this->table(['ID', 'Field', 'Current', 'Expected'], $differences);
                    return 1;
                }
                $this->info('All WordPress API values match the snapshot. Public HTML caches are separate.');
                return 0;
            }
            if (!in_array($action, ['status', 'dry-run'], true)) {
                $this->error('Choose status, dry-run, verify or reconcile.');
                return 1;
            }

            $pricing->validateSchedule();
            $now = CarbonImmutable::now(BookingPromotion::TIMEZONE);
            $this->line('Johannesburg: ' . $now->toDateTimeString() . ' (end exclusive)');
            $this->line('Environment: ' . app()->environment() . '; WordPress writes: '
                . (config('services.wordpress.writes_enabled') ? 'enabled' : 'disabled'));
            $legacy = app(WordPressResidencePromoText::class)->state();
            $this->line('Legacy wording snapshot: ' . ($legacy['status'] ?? 'none'));
            $snapshots = DB::table('booking_promotion_snapshots')->pluck('status', 'campaign_key');
            $offers = BookingPromotion::orderBy('starts_at')->get();
            $rows = [];
            foreach ($offers as $offer) {
                $rows[] = [
                    $offer->campaign_key, $offer->booking_year, $offer->type,
                    $offer->enabled ? 'yes' : 'no', $offer->activeAt($now) ? 'yes' : 'no',
                    $offer->starts_at, $offer->ends_at, $snapshots[$offer->campaign_key] ?? '-',
                ];
            }
            $this->table(['Key', 'Year', 'Type', 'Enabled', 'Active', 'Start', 'End', 'WP snapshot'], $rows);
            if ($action === 'status') {
                foreach (DB::table('booking_promotion_snapshots')->whereNotIn('status', ['active', 'restored'])->get() as $snapshot) {
                    foreach (json_decode($snapshot->targets, true, 512, JSON_THROW_ON_ERROR) as $target) {
                        if (!in_array($target['status'], ['unchanged', 'restored'], true)) {
                            $this->line("{$snapshot->campaign_key}: {$target['id']} {$target['field']} {$target['status']}");
                        }
                    }
                }
                return 0;
            }

            $offer = $this->option('campaign') ? $offers->firstWhere('campaign_key', $this->option('campaign'))
                : $pricing->websiteOffer($now);
            if (!$offer) {
                $this->error('Specify --campaign=KEY from the table.');
                return 1;
            }
            $quote = $offer->quote($this->option('fee'), $this->option('property'), $this->option('room'));
            $this->line('During-window fee: R' . ($quote['fee'] ?? $this->option('fee')));
            $this->line('Rules: ' . json_encode($offer->rules, JSON_UNESCAPED_SLASHES));
            $targets = $wordpress->preview($offer);
            $this->table(['Post', 'ID', 'Slug', 'Field', 'Current', 'Desired', 'Action'],
                array_map(function ($target) {
                    return [
                        $target['post_type'], $target['id'], $target['slug'], $target['field'],
                        $target['original_value'], $target['promotion_value'],
                        $target['status'] === 'unchanged' ? 'keep' : ($target['field'] === 'price_from' ? 'permanent' : 'temporary'),
                    ];
                }, $targets));
            $this->info('Read only. No WordPress or snapshot writes.');
            return 0;
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());
            return 1;
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }
}
