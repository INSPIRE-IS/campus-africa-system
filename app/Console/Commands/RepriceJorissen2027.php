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
        {--confirm= : Required for apply: APPLY_179}
        {--operator= : Staff initials or change ticket for the audit log}';
    
    // php artisan booking:jorissen-2027 --apply --confirm=APPLY_179 --operator=Jason

    protected $description = 'Preview or apply the reviewed 49 Jorissen 2027 rental correction';
    private const SNAPSHOT = '5b2742f9522abeeacea540b84328198e341d1fd78e343e88c99e249521094fac';
    private const BACKUP = 'ca49_rent_backup_20261227';
    private $log;
    private $run;

    public function handle(): int
    {
        $apply = $this->option('apply');
        $operator = trim((string) $this->option('operator'));
        $path = storage_path('logs/49-jorissen-2027.log');
        $this->run = (string) Str::uuid();
        $this->info("Run {$this->run} | {$path}");
        $this->log = fopen($path, 'ab');
        if (!$this->log || !flock($this->log, LOCK_EX | LOCK_NB)) {
            $this->error('Audit log unavailable or another run is in progress.');
            return 1;
        }

        $phase = 'blocked';
        try {
            $db = DB::connection();
            $this->audit('started', ['apply' => $apply, 'operator' => $operator,
                'account' => getenv('USER') ?: getenv('USERNAME'), 'database' => $db->getDatabaseName(), 'host' => gethostname()]);
            if ($apply && ($this->option('confirm') !== 'APPLY_179' || $operator === '')) {
                throw new RuntimeException('Apply requires --confirm=APPLY_179 and --operator=<initials or ticket>.');
            }
            if ($db->getDriverName() !== 'mysql' || $db->transactionLevel() !== 0) {
                throw new RuntimeException('Requires a fresh MySQL session.');
            }

            $pdo = $db->getPdo();
            $sql = $this->eligibilitySql();
            if (!$apply) {
                $this->review($pdo->query($sql)->fetchAll(PDO::FETCH_OBJ));
                $this->audit('preview_complete');
                $this->info('Preview only. No changes saved.');
                return 0;
            }

            // DDL implicitly commits on MySQL. Never create a table inside the write transaction.
            $pdo->exec('CREATE TABLE IF NOT EXISTS '.self::BACKUP.' LIKE booking_payments');
            $engines = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
                AND table_name IN ('booking_payments','".self::BACKUP."') AND engine='InnoDB'")->fetchColumn();
            if ((int) $engines !== 2 || $pdo->query('SELECT 1 FROM '.self::BACKUP.' LIMIT 1')->fetchColumn()) {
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
            $this->review($rows);
            $this->writeBatch($pdo, $rows);
            $this->audit('verified_before_commit', ['rows' => 179, 'backup' => self::BACKUP]);
            $phase = 'commit_unknown';
            $pdo->commit();
            $phase = 'committed_log_error';
            $this->audit('committed', ['rows' => 179]);
            $this->info('Committed and verified 179 payment rows. Backup: '.self::BACKUP);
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

    private function eligibilitySql(): string
    {
        return <<<'SQL'
-- Reviewed 27 Dec 2026. Never broaden the list when a booking fails eligibility.
SELECT b.id AS bid, p.id AS pid, b.roomType AS rt, s.studentType AS funding,
       p.monthly_rental AS rent, p.deposit AS dep, p.funded_monthly AS fm,
       p.total_top_up AS topup, p.updated_at AS previous_update,
       CASE b.roomType WHEN 6 THEN 6890 WHEN 7 THEN 5990 WHEN 8 THEN 5970 END AS target
FROM bookings_data b
JOIN room_types r ON r.id=b.roomType AND r.property_id=2
JOIN students_info s ON s.bookingId=b.id AND s.userUid=b.userId AND s.year=b.year
JOIN booking_payments p ON p.bookingId=b.id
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

    private function review(array $rows): void
    {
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
            $this->audit('planned', ['booking_id' => $row->bid, 'payment_id' => $row->pid,
                'previous_update' => $row->previous_update, 'before' => $row->before, 'after' => $row->after]);
        }

        $this->line(sprintf('%d eligible | rent -R%d | deposits -R%d | top-ups -R%d | %d deposits', count($rows), ...$totals));
        $this->audit('review', ['eligible' => count($rows), 'rent_reduction' => $totals[0],
            'deposit_reduction' => $totals[1], 'topup_reduction' => $totals[2], 'deposits' => $totals[3]]);
        if (count($rows) !== 179 || $totals !== [344100, 8260, 261500, 34]
            || hash('sha256', implode("\n", $lines)) !== self::SNAPSHOT) {
            throw new RuntimeException('Reviewed IDs, rates, funding or eligibility changed. Review the live extract again.');
        }
    }

    private function amounts($row, int $rent): array
    {
        $funded = (int) $row->fm === 5200 ? 5200 : $rent;
        return ['monthly_rental' => $rent, 'monthly_rental_total' => $rent * 10,
            'funded_monthly' => $funded, 'total_funded' => $funded * 10,
            'total_top_up' => ($rent - $funded) * 10, 'deposit' => $row->dep > 0 ? $rent : 0];
    }

    private function writeBatch(PDO $pdo, array $rows): void
    {
        $insert = $pdo->prepare('INSERT INTO ca49_prices VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($rows as $r) {
            $insert->execute([$r->bid, $r->pid, $r->rent, $r->target, $r->dep, $r->after['deposit'],
                $r->fm, $r->after['funded_monthly'], $r->topup, $r->after['total_top_up']]);
        }
        $backed = $pdo->exec('INSERT INTO '.self::BACKUP.' SELECT p.* FROM booking_payments p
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
        $line = json_encode(['at' => gmdate('c'), 'run' => $this->run, 'event' => $event] + $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
        if (fwrite($this->log, $line) !== strlen($line) || !fflush($this->log)
            || (function_exists('fsync') && !fsync($this->log))) {
            throw new RuntimeException('Unable to persist rental audit log.');
        }
    }
}
