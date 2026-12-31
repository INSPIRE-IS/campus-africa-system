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

## Approved reapplication after reversal (29 December)

Alex approved only the 179 reviewed bookings. The 48 manual checks and all new bookings are outside this batch. Deploy the updated command, keep both December snapshots and the shared storage/logs/49-jorissen-2027.log. The live reversal commit must be in this log. If it was rotated, locate the original audit evidence before proceeding. Do not fabricate a replacement entry.

1. Run `php artisan booking:jorissen-2027 --reapply` on the intended Forge release. This logs a preview without creating a backup or updating payments. Require the original reductions above, both backups verified, the correct reversal UUID and a completed preview. A count of 179 alone is insufficient.
2. Stop on any conflict. Check signed or issued agreements, later payments and external billing. Take a fresh backup and pause affected edits, signing and workers as described above. Repeat the preview.
3. Only after review: `php artisan booking:jorissen-2027 --reapply --apply --confirm=REAPPLY_179 --operator=Jason` (use actual operator). The transaction repeats eligibility and both historical comparisons, checking restored timestamps against the committed reversal. It creates a separate snapshot in ca49_rent_before_reapply_20261229. Never clear or reuse any populated backup.
4. Require 'Reapplication committed and verified 179 payment rows' and a committed audit event for this UUID. Retain all three backups and logs. Do not use the old --revert for this new run. No receipt, booking fee or refund is changed.

## Separate 31 December review

Deploy both the command and `app/Services/JorissenReviewWorkbook.php`. The original 179 are not part of this batch. No migration, scheduler, web route or general token expiry change. This is not a rerun of the earlier approval.

1. Run `php artisan booking:jorissen-2027 --additional --export-review`. This previews the additional 27 and saves a private workbook under storage/app/private/pricing-review. The first tab contains the 21 manual checks from the original 48, including the funding exception. The second tab shows proposed rents only. The separate 29 promotion checks are not a new rental list. This is a fixed December review, not a dynamic search for every application. Keep student numbers private and delete old exports according to retention policy.
2. Expected preview: 27, rent reduction R58,300 including R43,500 top-ups, 6 deposits reduced by R1,480. The December restore contained 39 active unsigned links with no year, created before these applications. Preview can price the exact reviewed cohort despite these links. **Rental writes cannot.** A new lease, list conflict, changed pricing snapshot or populated additional backup stops the run. Never modify the list or digest just to pass on live.
3. With separate authority for link retirement, pause affected signing, document generation, edits and workers and take a full backup. Preview `php artisan booking:jorissen-2027 --additional --retire-links`. Check the 39-link snapshot, old links still needed, issued paperwork and external leases. If approved, the same link command with `--apply --confirm=RETIRE_39 --operator=YOUR_TICKET` only deactivates those 39 links. It records IDs, previous timestamps and booking references in the private run log. It never deletes a file, assigns a year, issues a new link or updates prices. Do not use this to expire other students' links. Do not revive old links; issue fresh year-specific links if required.
4. Preview `php artisan booking:jorissen-2027 --additional` again. Require no active undated links, the exact totals and separate written approval of the 27. Check later receipts, deposits, communications and external agreements. With a fresh backup and affected writes paused, use that same command with `--apply --confirm=ADDITIONAL_27 --operator=YOUR_TICKET` only after approval. Require the committed audit event, 27 verified payments and the separate ca49_rent_extra_20261231 backup. Preserve all previous snapshots. No automatic reversal; the old --revert does not cover these 27.

## Interrupted or disputed run

If the commit outcome is unclear, check the backup count and compare current payment amounts by payment ID and bookingId to the logged before/after values. A verified_before_commit event is not a commit. Do not truncate the backup or rerun blindly. Before reverting, review later payments, manual edits and leases. Restore only the six reviewed pricing fields for rows still matching the recorded after-values, under a separately approved transaction. Never replace entire live payment rows.
