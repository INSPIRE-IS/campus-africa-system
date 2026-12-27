# Booking promotions (no admin UI)

Schedule in booking_promotions using local Africa/Johannesburg DATETIME, inclusive start and exclusive end. Use a unique campaign_key per run. enabled is the switch; active is derived. Check overlaps via booking:promotions status before enabling a row. Do not edit rules or keys after activation: the saved restoration targets deliberately do not follow rule edits. Use a new key for a replacement. Do not delete snapshots.

- percentage: discount_percent (0 < percent <= 100), optional excluded_property_ids (local property IDs).
- fixed_fee: fee in whole rand. fixed_fee_with_exceptions also needs room_fees keyed by **WordPress room IDs**.
- New online quotes and unpaid room-type changes use the booking year and the offer active at confirmation (Johannesburg time), after funding rules. Zero base fees stay zero. Save the amount and campaign together; clear the campaign when the new room is not eligible or the offer has ended.
- Student dashboard and Applications (with or without bed allocation): changing beds within a room type does not reprice the booking fee. Preserve paid fees, proof under review and booking-fee waivers. A zero fee automatically approved without payment is not a paid fee. Monthly rent and deposits follow their separate rules. No historical repricing.
- publish_fees: temporary residence bases and nonblank positive room overrides. publish_text: temporary ACF promo_text. residences maps allowed WP IDs to expected slugs. Permanent monthly rental updates are explicit price_from changes with a slug and expected from/to values. Never copy permanent_rentals into a new campaign by default.
- Private snapshots belong to the site database. The existing Christmas wording snapshot must remain in shared Laravel storage. Its end is overridden at handoff. Do not run the old Xmas reconcile manually.

## Forge release

1. Confirm production uses the intended WordPress endpoint, production environment, existing global WordPress API write permission and shared Christmas state. Staging must NOT write to live WordPress.
2. Run migrations before switching the new release into service. The schedule migration records the confirmed Christmas offer with its early end and enables year-end-2026. A separate migration inserts black-friday-2026 disabled, with the six residence targets, exclusions, dates, fixed fee and reference to the original snapshot. It does not replay the campaign or reconstruct individual WordPress writes. No extra seeder is required. Use the normal Forge cache rebuild and queue restart.
3. In the active production release run these checks. The first two are read-only.

    php artisan booking:promotions status
    php artisan booking:promotions dry-run --campaign=year-end-2026
    php artisan schedule:list | grep 'booking:promotions'

4. Expect a shared Christmas wording snapshot before midnight if activated. Verify eight residences, eight messages, nine overrides (two unchanged), three permanent rentals. Verify post identities and funding rules. Stop on any unexpected amount or REST error. Never run an old release's scheduler alongside this one.
5. Laravel applies pricing at request time. Forge must run schedule:run every minute. Check status and verify after activation and expiry. If the scheduler missed a run, the following command performs real writes for the current window. It cannot force a future activation.

    php artisan booking:promotions reconcile
    php artisan booking:promotions verify --campaign=year-end-2026

6. Check logged-out room pages and a new 2027 fee quote. Purge stale page caches as necessary. Verify both sharing exceptions, an ordinary single, Park Mews, waived and previously quoted bookings. Rental updates affect the WordPress rate used for new calculations, not a bulk update of stored leases.

## Retired Forge settings

After deployment and verification, remove BLACK_FRIDAY_2026_ENABLED, XMAS_BOOKING_FEE_ENABLED and WP_RESIDENCE_PROMO_TEXT_ENABLED from Forge. Check for any separately configured cron entries for the old commands. Keep WORDPRESS_API_WRITES_ENABLED, API credentials and both original snapshot files. Only the database scheduler should manage the handoff. Old CLI status screens show legacy configuration, not the active schedule. If reverting to old code, that release still needs its old switches.

## Early stop / recovery

Set enabled=0 for the correct campaign_key, leave the write switch ON and allow reconcile to finish. Verify restored status and prices before rolling back code. Do not drop the snapshots table. The three rental changes are permanent and deliberately skipped on restoration. If separately reversed, verify live prices against the saved targets first. A manual field change is not overwritten; investigate the flagged field before retrying. A confirmed write with a lost response is recognized on retry. Check Forge cron and logs when status remains activating/restoring. Do not clear locks while a job runs.
