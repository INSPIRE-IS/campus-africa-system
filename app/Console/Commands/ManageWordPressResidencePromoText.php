<?php

namespace App\Console\Commands;

use App\Services\WordPressResidencePromoText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ManageWordPressResidencePromoText extends Command
{
    protected $signature = 'wordpress:residence-promo-text
        {action=status : status, dry-run or reconcile}
        {--residence= : Limit a dry run to one configured WordPress residence ID}';

    protected $description = 'Preview or reconcile scheduled WordPress residence promo wording';

    public function handle(WordPressResidencePromoText $promo): int
    {
        $action = $this->argument('action');
        $residence = $this->option('residence');

        try {
            if ($residence !== null && ($action !== 'dry-run' || !ctype_digit((string) $residence))) {
                $this->error('--residence requires dry-run and a WordPress post ID.');
                return 1;
            }
            if ($action === 'reconcile') {
                $lock = Cache::lock('wp-residence-promo-text:' . $promo->statePath(), 600);
                if (!$lock->get()) {
                    $this->warn('Residence promo text reconciliation is already running.');
                    return 1;
                }
                try {
                    $this->info('Residence promo text: ' . $promo->reconcile());
                } finally {
                    $lock->release();
                }
            } elseif ($action === 'dry-run' || $action === 'status') {
                $state = $promo->state();
                [$start, $end] = $promo->window();
                $this->line('Window: ' . ($state['starts_at'] ?? $start->toIso8601String())
                    . ' to ' . ($state['ends_at'] ?? $end->toIso8601String()) . ' (exclusive)');
                $this->line('Enabled: ' . (config('wp_residence_promo_text.enabled') ? 'yes' : 'no'));
                $this->line('WordPress writes enabled: ' . (config('services.wordpress.writes_enabled') ? 'yes' : 'no'));
                $this->line('Saved state: ' . ($state['status'] ?? 'none'));
                $targets = $action === 'dry-run'
                    ? $promo->preview($residence === null ? null : (int) $residence) : ($state['targets'] ?? []);
                $this->table(['WP ID', 'Residence', $action === 'dry-run' ? 'Current' : 'Original', 'Promo text', 'Status'],
                    array_map(function ($target) {
                        return [$target['id'], $target['slug'], $target['original'], $target['message'], $target['status']];
                    }, $targets));
            } else {
                $this->error('Choose status, dry-run or reconcile.');
                return 1;
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());
            return 1;
        }

        return 0;
    }
}
