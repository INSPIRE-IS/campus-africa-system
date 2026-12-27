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

## Interrupted or disputed run

If the commit outcome is unclear, check the backup count and compare current payment amounts by payment ID and bookingId to the logged before/after values. A verified_before_commit event is not a commit. Do not truncate the backup or rerun blindly. Before reverting, review later payments, manual edits and leases. Restore only the six reviewed pricing fields for rows still matching the recorded after-values, under a separately approved transaction. Never replace entire live payment rows.
