# 49 Jorissen: 2027 rental adjustment

One-off, manual, MySQL/InnoDB only. Deploy only app/Console/Commands/RepriceJorissen2027.php. The reviewed booking list and eligibility query are embedded in the command. No separate SQL file, schedule, migration or WordPress writes. Treat the log and backup as confidential.

## Preview

Run from the current Forge release, on the intended database:

```sh
php artisan booking:jorissen-2027
```

The 27 December extract contained 216 approved bookings. Exclude the 28 undated active links, seven funding exceptions, the nonstandard rental, the manual payment edit and the already-correct row, counting overlaps once. The remaining 179 must match the exact reviewed booking/payment IDs, room types, funding labels and prices. A missing or changed record blocks the batch. Do not weaken the checks or add new applicants. Compare the planned booking IDs with the original preview and investigate changed records.

For February through November, reduce monthly rent from 7000 to 6890, 6300 to 5990 or 6100 to 5970 for the two-, three- and four-bedroom singles respectively. Fixed funding remains 5200 for 145 students; recalculate their ten-month top-ups. For the 34 full-rental records, the monthly funded amount and deposit follow rent, with zero top-up. Expected reductions: R344100 rent (includes R261500 top-ups), R8260 deposit. Booking fees and receipts do not change.

## Apply once

Confirm deposits, reconcile any receipts separately, take a database backup and pause booking, funding, payment and lease edits including workers during the run. The lease check is not a lock on external signing or email systems. Check for outstanding agreements outside the system. Ensure storage/logs is shared across deployments and writable, and the DB user has CREATE and CREATE TEMPORARY TABLES privileges.

```sh
php artisan booking:jorissen-2027 --apply --confirm=APPLY_179 --operator=YOUR_TICKET
```

Use your own initials or change ticket. Read the result, not just the row plans. storage/logs/49-jorissen-2027.log is append-only JSON lines grouped by run UUID. Retain a secure off-site copy. Only a committed event confirms the write. The transaction backs up the original payment rows to ca49_rent_backup_20261227 and verifies all 179 new balances before committing. The table itself may remain empty on failure. A nonempty backup blocks reapplication.

## Reverse only the 27 December committed run

The first adjustment committed 179 rows (run 8cd62b38-ee67-4837-a627-c708b684a6ae). Preserve the original log and backup. This reversal is a second audited event, not a history rewrite. It does not revert public rates or future bookings.

1. Keep a fresh full backup. Review later receipts, leases, student communications and any external billing first. Pause pricing, allocation, document generation and worker activity for the affected applications. Stop if the previous rates would conflict with a quoted or signed agreement.
2. Run `php artisan booking:jorissen-2027 --revert`. Require a successful preview, 179 eligible, increases of R344100 rent, R8260 deposits and R261500 top-ups (part of rental), 34 deposits. If blocked, investigate IDs, leases, MySQL time zone and timestamps; never bypass the guard.
3. Only with reversal authority: `php artisan booking:jorissen-2027 --revert --apply --confirm=REVERT_179 --operator=YOUR_TICKET`. Both previews and writes log direction and original run. Apply locks and rechecks; a missing or edited row, an eligibility mismatch or a failed verification blocks the whole batch. Check the committed event for this reversal UUID. Preserve ca49_rent_before_revert_20261227 as the second snapshot. No refund or receipt is processed.
4. Export the restored records with the exact IDs for written approval. Disclose the initial change and reversal dates. A future repricing needs fresh checks and a new approved batch; the original command cannot write over either backup.

## Interrupted or disputed run

If the commit outcome is unclear, check the backup count and compare current payment amounts by payment ID and bookingId to the logged before/after values. A verified_before_commit event is not a commit. Do not truncate the backup or rerun blindly. Before reverting, review later payments, manual edits and leases. Restore only the six reviewed pricing fields for rows still matching the recorded after-values, under a separately approved transaction. Never replace entire live payment rows.
