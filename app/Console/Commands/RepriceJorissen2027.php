<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;

class RepriceJorissen2027 extends Command
{
    protected $signature = 'booking:jorissen-2027
        {--apply : Write the reviewed batch instead of previewing}
        {--revert : Restore the original amounts of the committed batch only}
        {--reapply : Reprice only the approved 179 after the December reversal}
        {--confirm= : Required for writes: APPLY_179, REVERT_179 or REAPPLY_179}
        {--operator= : Staff initials or change ticket for the audit log}';
    
    // php artisan booking:jorissen-2027 --apply --confirm=APPLY_179 --operator=Jason

    protected $description = 'Preview or apply the reviewed 49 Jorissen 2027 rental correction';
    private const SNAPSHOT = '5b2742f9522abeeacea540b84328198e341d1fd78e343e88c99e249521094fac';
    private const BACKUP = 'ca49_rent_backup_20261227';
    private const REVERSAL_BACKUP = 'ca49_rent_before_revert_20261227';
    private const REAPPLY_BACKUP = 'ca49_rent_before_reapply_20261229';
    private const ORIGINAL_RUN = '8cd62b38-ee67-4837-a627-c708b684a6ae';
    private const COMMITTED_AT = '2026-12-27T15:11:49+00:00';
    private $log;
    private $run;

    public function handle(): int
    {
        $apply = $this->option('apply');
        $revert = $this->option('revert');
        $reapply = $this->option('reapply');
        if ($revert && $reapply) {
            $this->error('Choose either --revert or --reapply, not both.');
            return 1;
        }
        $backup = $reapply ? self::REAPPLY_BACKUP : ($revert ? self::REVERSAL_BACKUP : self::BACKUP);
        $confirmation = $reapply ? 'REAPPLY_179' : ($revert ? 'REVERT_179' : 'APPLY_179');
        $this->info($reapply ? 'REAPPLY: 179 approved rentals only' :
            ($revert ? 'REVERT: restore the original 179 rental quotes' : 'FORWARD: reviewed rental correction'));
        $operator = trim((string) $this->option('operator'));
        $path = storage_path('logs/49-jorissen-2027.log');
        $this->run = (string) Str::uuid();
        $this->info("Run {$this->run} | {$path}");
        $this->log = fopen($path, $reapply ? 'a+b' : 'ab');
        if (!$this->log || !flock($this->log, LOCK_EX | LOCK_NB)) {
            $this->error('Audit log unavailable or another run is in progress.');
            return 1;
        }

        $phase = 'blocked';
        try {
            $db = DB::connection();
            $this->audit('started', ['apply' => $apply, 'operator' => $operator,
                'account' => getenv('USER') ?: getenv('USERNAME'), 'database' => $db->getDatabaseName(), 'host' => gethostname()]);
            if ($apply && ($this->option('confirm') !== $confirmation || $operator === '')) {
                throw new RuntimeException("Write requires --confirm={$confirmation} and --operator=<initials or ticket>.");
            }
            if ($db->getDriverName() !== 'mysql' || $db->transactionLevel() !== 0) {
                throw new RuntimeException('Requires a fresh MySQL session.');
            }

            $pdo = $db->getPdo();
            if ($reapply) {
                $this->checkReapplyBackup($pdo);
            }
            $sql = $this->eligibilitySql($revert);
            if ($revert && (int) $pdo->query('SELECT COUNT(*) FROM '.self::BACKUP)->fetchColumn() !== 179) {
                throw new RuntimeException('Expected exactly 179 rows in the original backup.');
            }
            if (!$apply) {
                $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_OBJ);
                $this->review($pdo, $rows, false);
                $this->audit('preview_complete');
                $this->info('Preview only. No changes saved.');
                return 0;
            }

            // DDL implicitly commits on MySQL. Never create a table inside the write transaction.
            $pdo->exec('CREATE TABLE IF NOT EXISTS '.$backup.' LIKE booking_payments');
            $engines = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
                AND table_name IN ('booking_payments','".$backup."') AND engine='InnoDB'")->fetchColumn();
            if ((int) $engines !== 2 || $pdo->query('SELECT 1 FROM '.$backup.' LIMIT 1')->fetchColumn()) {
                throw new RuntimeException('Requires InnoDB and an empty backup. Check previous runs; never truncate the backup.');
            }
            $pdo->exec('CREATE TEMPORARY TABLE ca49_prices (
                bid BIGINT PRIMARY KEY, pid BIGINT UNIQUE NOT NULL,
                old_rent INT, new_rent INT, old_dep INT, new_dep INT,
                old_fm INT, new_fm INT, old_topup INT, new_topup INT
            ) ENGINE=InnoDB');

            $pdo->beginTransaction();
            $phase = 'rolled_back';
            $rows = $pdo->query($sql.' FOR UPDATE')->fetchAll(PDO::FETCH_OBJ);
            $this->review($pdo, $rows, true);
            $this->writeBatch($pdo, $rows, $backup);
            $this->audit('verified_before_commit', ['rows' => 179, 'backup' => $backup]);
            $phase = 'commit_unknown';
            $pdo->commit();
            $phase = 'committed_log_error';
            $this->audit('committed', ['rows' => 179]);
            $this->info(($reapply ? 'Reapplication committed' : ($revert ? 'Reversal committed' : 'Committed')).' and verified 179 payment rows. Backup: '.$backup);
            return 0;
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $phase = $pdo->rollBack() ? 'rolled_back' : 'rollback_unknown';
            }
            $this->error($phase.': '.$e->getMessage());
            try {
                $this->audit($phase, ['error' => get_class($e), 'code' => $e->getCode()]);
            } catch (Throwable $logError) {
                $this->error('Audit write failed. Check the backup and live amounts before retrying.');
            }
            return 1;
        } finally {
            fclose($this->log);
        }
    }

    private function eligibilitySql(bool $revert): string
    {
        // Reuse the original eligibility rules, but price from the immutable backup on reversal.
        $source = $revert ? self::BACKUP : 'booking_payments';
        return <<<SQL
-- Reviewed 27 Dec 2026. Never broaden the list when a booking fails eligibility.
SELECT b.id AS bid, p.id AS pid, b.roomType AS rt, s.studentType AS funding,
       p.monthly_rental AS rent, p.deposit AS dep, p.funded_monthly AS fm,
       p.total_top_up AS topup, p.updated_at AS previous_update,
       CASE b.roomType WHEN 6 THEN 6890 WHEN 7 THEN 5990 WHEN 8 THEN 5970 END AS target
FROM bookings_data b
JOIN room_types r ON r.id=b.roomType AND r.property_id=2
JOIN students_info s ON s.bookingId=b.id AND s.userUid=b.userId AND s.year=b.year
JOIN {$source} p ON p.bookingId=b.id
LEFT JOIN (SELECT DISTINCT userUid FROM user_lease_token
           WHERE year=2027 OR (year IS NULL AND active=1 AND deleted_at IS NULL)) t ON t.userUid=b.userId
LEFT JOIN (SELECT DISTINCT userUid FROM user_files
           WHERE (year=2027 OR year IS NULL) AND fileId IN ('moveIn','tempMoveIn')) f ON f.userUid=b.userId
LEFT JOIN (SELECT userUid, MAX(action REGEXP '(^|[^a-z])lease([^a-z]|$)') AS lease_event,
                  MAX(IF(action='Booking Payment Updated',created_at,NULL)) AS last_edit
           FROM action_lists WHERE year=2027 GROUP BY userUid) a ON a.userUid=b.userId
WHERE b.year=2027 AND b.property=2 AND b.id IN (
    25178,25180,25185,25203,25223,25226,25247,25248,25255,25261,25269,25279,
    25290,25322,25324,25339,25349,25360,25375,25409,25439,25442,25445,25521,
    25535,25542,25545,25546,25566,25594,25609,25633,25655,25658,25672,25679,
    25704,25706,25712,25724,25742,25751,25880,25890,25892,26003,26011,26014,
    26045,26056,26064,26074,26075,26080,26087,26116,26129,26140,26164,26196,
    26206,26207,26215,26227,26228,26248,26255,26259,26280,26321,26342,26344,
    26354,26356,26360,26366,26397,26405,26412,26425,26438,26457,26463,26479,
    26495,26504,26520,26524,26540,26550,26553,26559,26564,26580,26604,26627,
    26628,26637,26649,26674,26688,26694,26713,26725,26735,26737,26739,26741,
    26750,26752,26763,26780,26814,26841,26849,26850,26858,26876,26892,26893,
    26895,26896,26902,26906,26915,26937,26939,26943,26947,26953,26957,26960,
    26961,26982,26983,26990,26993,26995,27023,27032,27042,27044,27048,27056,
    27062,27075,27079,27083,27106,27111,27114,27116,27118,27127,27134,27144,
    27152,27154,27155,27163,27171,27175,27177,27180,27186,27189,27191,27196,
    27206,27213,27306,27326,27334,27345,27372,27373,27395,27399,27407
)
  AND b.deleted_at IS NULL AND s.deleted_at IS NULL AND p.deleted_at IS NULL
  AND COALESCE(b.cancelled,0)=0 AND s.rob_60_cancelled=0 AND s.rob_10_fee=2
  AND b.lease_from_date='2027-02-01' AND b.lease_to_date='2027-11-30'
  AND b.lease_unique IS NULL AND s.rob_50_approve=0
  AND s.rob_55_lease=3 AND s.rob_51_temp_lease_approve=3
  AND t.userUid IS NULL AND f.userUid IS NULL AND COALESCE(a.lease_event,0)=0
  AND (a.last_edit IS NULL OR a.last_edit<b.created_at)
  AND r.room_map_slug=CASE b.roomType WHEN 6 THEN '1848' WHEN 7 THEN '1847' WHEN 8 THEN '1843' END
  AND COALESCE(s.nsfas_bursar,0)=0 AND COALESCE(p.nsfas_rate,0)=0
  AND p.deposit_waived=0 AND p.rob_deposit_waived=0 AND p.monthly_pop_amount IS NULL
  AND COALESCE(p.send_to_student,0)=0 AND COALESCE(p.send_to_sponsor,0)=0
  AND p.monthly_rental=CASE b.roomType WHEN 6 THEN 7000 WHEN 7 THEN 6300 WHEN 8 THEN 6100 END
  AND p.monthly_rental_total=p.monthly_rental*10
  AND p.total_funded=p.funded_monthly*10
  AND p.total_top_up=(p.monthly_rental-p.funded_monthly)*10
  AND ((p.funded_monthly=5200 AND p.deposit=0 AND s.studentType IN ('NSFAS','FUNZA','GCRA'))
    OR (p.funded_monthly=p.monthly_rental AND p.deposit=p.monthly_rental AND s.studentType IN ('Cash / Direct','Bursary')))
  AND NOT EXISTS (SELECT 1 FROM booking_payments dup
                  WHERE dup.bookingId=b.id AND dup.deleted_at IS NULL AND dup.id<>p.id)
ORDER BY b.id
SQL;
    }

    private function review(PDO $pdo, array $rows, bool $lock): void
    {
        $revert = $this->option('revert');
        if (($revert || $this->option('reapply')) && count($rows) !== 179) {
            $original = $pdo->query('SELECT bookingId FROM '.self::BACKUP)->fetchAll(PDO::FETCH_COLUMN);
            $missing = array_values(array_diff($original, array_column($rows, 'bid')));
            $this->audit('eligibility_conflicts', ['booking_ids' => $missing]);
            throw new RuntimeException('Eligibility changed. Check missing or duplicate bookings: '.implode(', ', $missing));
        }

        $lines = [];
        $totals = [0, 0, 0, 0];
        foreach ($rows as $row) {
            $lines[] = implode('|', [$row->bid, $row->pid, $row->rt, $row->funding,
                (int) $row->rent, (int) $row->dep, (int) $row->fm, (int) $row->topup]);
            $row->before = $this->amounts($row, (int) $row->rent);
            $row->after = $this->amounts($row, (int) $row->target);
            $totals[0] += ($row->rent - $row->target) * 10;
            $totals[1] += $row->dep - $row->after['deposit'];
            $totals[2] += $row->topup - $row->after['total_top_up'];
            $totals[3] += $row->dep > 0 ? 1 : 0;
            if ($revert) {
                [$row->before, $row->after] = [$row->after, $row->before];
            }
        }

        $sign = $revert ? '+' : '-';
        $this->line(sprintf("%d eligible | rent {$sign}R%d | deposits {$sign}R%d | top-ups {$sign}R%d | %d deposits", count($rows), ...$totals));
        $direction = $revert ? -1 : 1;
        $this->audit('review', ['eligible' => count($rows), 'rent_reduction' => $direction * $totals[0],
            'deposit_reduction' => $direction * $totals[1], 'topup_reduction' => $direction * $totals[2],
            'deposits' => $totals[3]]);
        if (count($rows) !== 179 || $totals !== [344100, 8260, 261500, 34]
            || hash('sha256', implode("\n", $lines)) !== self::SNAPSHOT) {
            throw new RuntimeException('Reviewed IDs, rates, funding or eligibility changed. Review the live extract again.');
        }
        if ($revert) {
            $this->checkReversal($pdo, $rows, $lock);
        } elseif ($this->option('reapply')) {
            $this->checkRestoredPayments($pdo, $rows, $lock);
        }
        foreach ($rows as $row) {
            $this->audit($revert ? 'restore_planned' : 'planned', [
                'booking_id' => $row->bid, 'payment_id' => $row->pid, 'previous_update' => $row->previous_update,
                'before' => $row->before, 'after' => $row->after,
            ]);
        }
    }

    private function amounts($row, int $rent): array
    {
        $funded = (int) $row->fm === 5200 ? 5200 : $rent;
        return ['monthly_rental' => $rent, 'monthly_rental_total' => $rent * 10,
            'funded_monthly' => $funded, 'total_funded' => $funded * 10,
            'total_top_up' => ($rent - $funded) * 10, 'deposit' => $row->dep > 0 ? $rent : 0];
    }

    private function checkReversal(PDO $pdo, array $rows, bool $lock): void
    {
        // Compare every other payment column too. Don't overwrite a later edit, even
        // when monthly rent is unchanged. The application may have progressed since preview.
        $originals = $pdo->query('SELECT * FROM '.self::BACKUP.' ORDER BY id'.($lock ? ' FOR UPDATE' : ''))
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $current = $pdo->query('SELECT p.*, UNIX_TIMESTAMP(p.updated_at) AS changed_epoch
            FROM booking_payments p JOIN '.self::BACKUP.' old ON old.id=p.id AND old.bookingId=p.bookingId
            ORDER BY p.id'.($lock ? ' FOR UPDATE' : ''))->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $blocked = [];
        $commitTime = strtotime(self::COMMITTED_AT);
        foreach ($rows as $row) {
            $original = $originals[$row->pid] ?? [];
            $live = $current[$row->pid] ?? [];
            $timestamp = $live['changed_epoch'] ?? 0;
            unset($live['changed_epoch']);
            $matches = $timestamp >= $commitTime - 2 && $timestamp <= $commitTime;
            foreach ($row->before as $field => $expected) {
                if (!isset($live[$field], $original[$field])
                    || (float) $live[$field] !== (float) $expected
                    || (float) $original[$field] !== (float) $row->after[$field]) {
                    $matches = false;
                }
                unset($original[$field], $live[$field]);
            }
            $row->previous_update = $live['updated_at'] ?? null;
            unset($original['updated_at'], $live['updated_at']);
            if (!$matches || $original !== $live) {
                $blocked[] = $row->bid;
            }
        }
        if ($blocked) {
            $this->audit('reversal_conflicts', ['booking_ids' => $blocked]);
            throw new RuntimeException('Changed or missing payments; check booking IDs: '.implode(', ', $blocked));
        }
    }

    private function checkReapplyBackup(PDO $pdo): void
    {
        $query = $pdo->prepare('SELECT engine FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $query->execute([self::REAPPLY_BACKUP]);
        $engine = $query->fetchColumn();
        if ($engine !== false && ($engine !== 'InnoDB' || $pdo->query('SELECT 1 FROM '.self::REAPPLY_BACKUP.' LIMIT 1')->fetchColumn())) {
            throw new RuntimeException('Reapply backup occupied or not InnoDB. Stop; never empty it.');
        }
    }

    private function checkRestoredPayments(PDO $pdo, array $rows, bool $lock): void
    {
        // The reversal set updated_at=NOW() in one statement. Check against the live
        // commit, not the preview time or a timestamp inferred from today's payments.
        rewind($this->log);
        $commit = null;
        while (($line = fgets($this->log)) !== false) {
            $event = json_decode($line, true);
            if (($event['event'] ?? '') === 'committed' && ($event['direction'] ?? '') === 'reversal'
                && ($event['original_run'] ?? '') === self::ORIGINAL_RUN && ($event['rows'] ?? 0) === 179) {
                $commit = $event;
            }
        }
        if (!$commit || empty($commit['run']) || !strtotime($commit['at'] ?? '')) {
            throw new RuntimeException('Missing committed reversal in the shared audit log. Check the original release log.');
        }
        $at = strtotime($commit['at']);
        $suffix = ' ORDER BY id'.($lock ? ' FOR UPDATE' : '');
        $original = $pdo->query('SELECT * FROM '.self::BACKUP.$suffix)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $discounted = $pdo->query('SELECT * FROM '.self::REVERSAL_BACKUP.$suffix)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $current = $pdo->query('SELECT p.*, UNIX_TIMESTAMP(p.updated_at) AS restored_epoch FROM booking_payments p
            JOIN '.self::BACKUP.' b ON b.id=p.id AND b.bookingId=p.bookingId ORDER BY p.id'.($lock ? ' FOR UPDATE' : ''))
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        if (count($original) !== 179 || count($discounted) !== 179 || count($current) !== 179) {
            throw new RuntimeException('Both historical backups and matching payments must each contain 179 rows.');
        }
        $blocked = [];
        $times = [];
        foreach ($rows as $row) {
            $old = $original[$row->pid] ?? [];
            $prior = $discounted[$row->pid] ?? [];
            $live = $current[$row->pid] ?? [];
            $stamp = $live['restored_epoch'] ?? 0;
            $times[$stamp] = true;
            unset($live['restored_epoch'], $live['updated_at'], $old['updated_at'], $prior['updated_at']);
            $ok = $stamp >= $at - 2 && $stamp <= $at && $live === $old;
            foreach ($row->after as $field => $amount) {
                if (!isset($prior[$field]) || (float) $prior[$field] !== (float) $amount) {
                    $ok = false;
                }
                unset($prior[$field], $old[$field]);
            }
            if (!$ok || $prior !== $old) {
                $blocked[] = $row->bid;
            }
        }
        if ($blocked || count($times) !== 1) {
            $this->audit('reapply_conflicts', ['booking_ids' => $blocked]);
            throw new RuntimeException('Changed payment or reversal timestamp. Check booking IDs: '.implode(', ', $blocked));
        }
        $this->audit('restoration_verified', ['reversal_run' => $commit['run'], 'restored_at' => gmdate('c', $stamp)]);
        $this->info('Both backups verified. All 179 restored payments match. Reversal: '.$commit['run']);
    }

    private function writeBatch(PDO $pdo, array $rows, string $backup): void
    {
        $insert = $pdo->prepare('INSERT INTO ca49_prices VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($rows as $r) {
            $insert->execute([$r->bid, $r->pid, $r->before['monthly_rental'], $r->after['monthly_rental'],
                $r->before['deposit'], $r->after['deposit'], $r->before['funded_monthly'],
                $r->after['funded_monthly'], $r->before['total_top_up'], $r->after['total_top_up']]);
        }
        $backed = $pdo->exec('INSERT INTO '.$backup.' SELECT p.* FROM booking_payments p
            JOIN ca49_prices q ON q.pid=p.id AND q.bid=p.bookingId');
        if ($backed !== 179) {
            throw new RuntimeException('Incomplete backup.');
        }

        $changed = $pdo->exec(<<<'SQL'
UPDATE booking_payments p JOIN ca49_prices q ON q.pid=p.id AND q.bid=p.bookingId
SET p.monthly_rental=q.new_rent, p.monthly_rental_total=q.new_rent*10,
    p.funded_monthly=q.new_fm, p.total_funded=q.new_fm*10,
    p.total_top_up=q.new_topup, p.deposit=q.new_dep, p.updated_at=NOW()
WHERE p.deleted_at IS NULL AND p.monthly_rental=q.old_rent AND p.deposit=q.old_dep
  AND p.funded_monthly=q.old_fm AND p.total_top_up=q.old_topup
  AND p.total_funded=q.old_fm*10 AND p.monthly_rental_total=q.old_rent*10
  AND p.deposit_waived=0 AND p.rob_deposit_waived=0
SQL
        );
        $verified = $pdo->query(<<<'SQL'
SELECT COUNT(*) FROM ca49_prices q JOIN booking_payments p
  ON p.id=q.pid AND p.bookingId=q.bid AND p.deleted_at IS NULL
WHERE p.monthly_rental=q.new_rent AND p.monthly_rental_total=q.new_rent*10
  AND p.funded_monthly=q.new_fm AND p.total_funded=q.new_fm*10
  AND p.deposit=q.new_dep AND p.total_top_up=q.new_topup
  AND p.total_funded+p.total_top_up=p.monthly_rental_total
SQL
        )->fetchColumn();
        if ($changed !== 179 || (int) $verified !== 179) {
            throw new RuntimeException('Payment update or verification count mismatch.');
        }
    }

    // Fail closed before commit: a successful logger fallback is not an audit trail.
    private function audit(string $event, array $data = []): void
    {
        if ($this->option('revert')) {
            $data = ['direction' => 'reversal', 'original_run' => self::ORIGINAL_RUN] + $data;
        } elseif ($this->option('reapply')) {
            $data = ['direction' => 'reapply', 'original_run' => self::ORIGINAL_RUN] + $data;
        }
        $line = json_encode(['at' => gmdate('c'), 'run' => $this->run, 'event' => $event] + $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
        if (fwrite($this->log, $line) !== strlen($line) || !fflush($this->log)
            || (function_exists('fsync') && !fsync($this->log))) {
            throw new RuntimeException('Unable to persist rental audit log.');
        }
    }
}
