<?php

namespace App\Console\Commands;

use App\Models\BookingPromotion;
use App\Services\WordPressBookingFeePromotionService;
use App\Services\WordPressUpdates;
use App\Services\WordPressWording;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ManageWordPressUpdates extends Command
{
    protected $signature = 'wordpress:updates {action=history : preview, apply, schedule, restore, cancel, run, history or show}
        {--year-end : Correct the active year-end copy; restore at campaign expiry}
        {--residence= : WordPress residence ID}
        {--field= : booking_fee_wording or promo_text}
        {--value= : Exact text value}
        {--null : Send a literal JSON null, not an empty string}
        {--at= : YYYY-MM-DD HH:MM Johannesburg}
        {--restore-at= : YYYY-MM-DD HH:MM Johannesburg}
        {--by= : Staff name or ticket reference}
        {--id= : History ID for show, cancel or restore}
        {--test : Label a temporary single-field test; requires --restore-at}
        {--confirm= : Approval code from preview, or row ID for restore/cancel}';

        // After deploying through Forge and running the migration, preview the live wording:
        // php artisan wordpress:updates preview --year-end
        // Review the before and after text, then use the confirmation code printed by your server to apply it immediately:
        // php artisan wordpress:updates apply --year-end --by=Jason --confirm=CODE
        // php artisan wordpress:updates apply --year-end --by=Jason --confirm=0e9e89b4d169812a
        // review the history of changes:
        // php artisan wordpress:updates history
        // review the history of changes for a specific residence:
        // php artisan wordpress:updates history --residence=1234
        // php artisan booking:promotions verify --campaign=year-end-2026

        // protected $description = 'Inspect Laravel WordPress writes and schedule guarded residence wording edits';

    public function handle(WordPressWording $wording, WordPressBookingFeePromotionService $site): int
    {
        $action = $this->argument('action');
        $lock = null;
        try {
            $id = (int) $this->option('id');
            $post = (int) $this->option('residence');
            if (in_array($action, ['history', 'show'], true)) {
                $query = DB::table(WordPressUpdates::TABLE)->orderByDesc('id');
                if ($action === 'show') {
                    $change = $query->where('id', $id)->first();
                    if (!$change) {
                        throw new RuntimeException('Unknown update ID.');
                    }
                    $this->line(json_encode($change, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                } else {
                    if ($post) {
                        $query->where('post_id', $post);
                    }
                    $this->table(['ID', 'Time', 'Who', 'Source', 'Campaign', 'Post', 'Field', 'Status', 'Apply', 'Restore', 'Undo of'],
                        $query->limit(60)->get()->map(function ($row) {
                            return [$row->id, $row->created_at, $row->actor, $row->source, $row->campaign_key,
                                $row->post_id, $row->field, $row->status, $row->apply_at, $row->restore_at, $row->restore_of];
                        })->all());
                }
                return 0;
            }
            if (!in_array($action, ['preview', 'apply', 'schedule', 'restore', 'cancel', 'run'], true)) {
                throw new RuntimeException('See php artisan help wordpress:updates.');
            }
            if ($action !== 'preview') {
                $lock = Cache::lock('booking:promotions:wordpress', 900);
                if (!$lock->get()) {
                    throw new RuntimeException('WordPress reconciliation is running. Try again shortly.');
                }
            }

            $now = CarbonImmutable::now(BookingPromotion::TIMEZONE);
            $start = $this->option('at') !== null ? $this->dateOption('at') : $now;
            $actor = trim((string) $this->option('by'));
            if (!in_array($action, ['run', 'preview'], true) && ($actor === '' || strlen($actor) > 100)) {
                throw new RuntimeException('Supply --by=NAME for the change history.');
            }
            if (in_array($action, ['restore', 'cancel'], true)) {
                if (!$id || (string) $id !== $this->option('confirm')) {
                    throw new RuntimeException('Inspect show --id=N, then use --id=N --confirm=N.');
                }
                if ($action === 'cancel') {
                    $wording->cancel($id, $actor);
                    $this->info("Cancelled scheduled edit {$id}.");
                    return 0;
                }
                $ids = [$wording->restore($id, $actor, $start)];
                $this->info("Restore requested for {$id} at {$start} SAST.");
            } elseif ($action !== 'run') {
                if ($this->option('residence') !== null && (!ctype_digit($this->option('residence')) || $post <= 0)) {
                    throw new RuntimeException('Specify a positive post ID.');
                }
                if ($this->option('year-end')) {
                    if ($this->option('field') || $this->option('value') !== null || $this->option('null') || $this->option('restore-at')) {
                        throw new RuntimeException('The year-end preset has its own wording and end date.');
                    }
                    $plans = $wording->yearEnd($post ?: null);
                    $end = CarbonImmutable::parse(BookingPromotion::where('campaign_key', 'year-end-2026')->firstOrFail()->ends_at, BookingPromotion::TIMEZONE);
                } else {
                    if (!$post || ($this->option('value') !== null) === (bool) $this->option('null')) {
                        throw new RuntimeException('Provide --residence=ID --field=FIELD and either --value=TEXT or --null.');
                    }
                    $field = (string) $this->option('field');
                    $address = $site->readCampaignPost('residences', $post);
                    $wording->checkOwnership($post, $field);
                    $plans = [$wording->plan($address, $field, $this->option('value'))];
                    $end = $this->option('restore-at') !== null ? $this->dateOption('restore-at') : null;
                }
                if ($this->option('test') && (!$end || count($plans) !== 1 || $this->option('year-end'))) {
                    throw new RuntimeException('A test requires one explicit field and --restore-at.');
                }
                if (!$plans) {
                    $this->info('No changes required.');
                    return 0;
                }
                $review = [];
                foreach ($plans as $plan) {
                    $this->line("{$plan['post_id']} {$plan['slug']} {$plan['field']}");
                    $this->line('Before: ' . $plan['before_value']);
                    $this->line('After:  ' . $plan['requested_value']);
                    unset($plan['created_at'], $plan['updated_at'], $plan['actor']);
                    $review[] = $plan;
                }
                $code = substr(hash('sha256', WordPressUpdates::encode([$review, $this->option('at'), $end ? (string) $end : null, $this->option('test')])), 0, 16);
                $this->line('Restore: ' . ($end ? $end . ' SAST' : 'manual only'));
                if ($action === 'preview') {
                    $this->info('Read only. Review before using --confirm=' . $code);
                    return 0;
                }
                if (!hash_equals($code, (string) $this->option('confirm'))) {
                    throw new RuntimeException('Run preview with the same options first. The plan has not been approved.');
                }
                if (($action === 'schedule' && $start->lte($now)) || ($action === 'apply' && $this->option('at') !== null)) {
                    throw new RuntimeException('Use apply for now, or schedule with a future --at.');
                }
                $ids = $wording->schedule($plans, $actor, $start, $end,
                    $this->option('test') ? 'test_text' : ($action === 'schedule' ? 'scheduled' : 'manual'));
                $this->line('History IDs: ' . implode(', ', $ids));
                if ($action === 'schedule') {
                    return 0;
                }
            }

            $issues = $wording->due($ids ?? null);
            foreach ($issues as $number => $message) {
                $this->error("#{$number}: {$message}");
            }
            if (!empty($ids)) {
                $this->table(['ID', 'Post', 'Field', 'Status', 'Restore at'], DB::table(WordPressUpdates::TABLE)
                    ->whereIn('id', $ids)->orWhereIn('restore_of', $ids)
                    ->get(['id', 'post_id', 'field', 'status', 'restore_at'])->map(function ($row) {
                        return (array) $row;
                    })->all());
            }
            return $issues ? 1 : 0;
        } catch (Throwable $error) {
            $this->error($error->getMessage());
            return 1;
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    private function dateOption(string $name): CarbonImmutable
    {
        $value = (string) $this->option($name);
        $at = CarbonImmutable::createFromFormat('!Y-m-d H:i', $value, BookingPromotion::TIMEZONE);
        if (!$at || $at->format('Y-m-d H:i') !== $value) {
            throw new RuntimeException('Use YYYY-MM-DD HH:MM in Johannesburg time.');
        }
        return $at;
    }
}
