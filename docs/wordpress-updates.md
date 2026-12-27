# WordPress field history and temporary wording

Deploy the migration with this release before switching traffic. Every integrated HTTP write needs the wordpress_updates table (including the room Online toggle). The CLI only edits residence booking_fee_wording and promo_text. It cannot arbitrarily undo prices, rents or availability. No new env switch or admin page. The existing production booking:promotions reconcile job processes due edits and restores each minute, using the same cache lock as the manual command. Confirm the global WordPress write switch and Forge scheduler stay enabled.

## Missed year-end change

From the active production release (no URL or password arguments):

    php artisan booking:promotions status
    php artisan wordpress:updates preview --year-end

Review the actual text on all 8 residences and the raw fee lists on the 3 exceptions. The other 5 lists are untouched. Preview issues GETs only. A changed value, time, endpoint or selection invalidates the confirmation code. Use the code printed on YOUR server, not one from an example.

    php artisan wordpress:updates apply --year-end --by=Jason --confirm=CODE
    php artisan wordpress:updates history
    php artisan booking:promotions verify --campaign=year-end-2026
    php artisan wordpress:updates preview --year-end

Expect up to 11 confirmed fields, matching campaign verification, then no more proposed edits. The preset never writes numeric fields. The two sharing exceptions keep their rate. Allow for content caching: also check signed-out residence and room pages. For a single residence, repeat --residence=POST_ID on both preview and apply. If WP does not expose the expected fields to authenticated edit requests or the text differs, inspect the preview/error instead of forcing the update.

To schedule instead of applying immediately, use preview then schedule with the SAME future --at="2026-12-28 07:00" and other options. Times are Johannesburg, 24-hour. The preset requires the year-end campaign to still be active. The command never backdates writes. Expired windows are skipped. If the promotion ends early the next reconcile also retires the corrections.

The manual fee wording returns to its exact saved baseline at campaign expiry. The eight promo_text fields remain owned by the campaign. At expiry its snapshot restores the **pre-promotion** wording, not the expired advertisement. This does not alter January price restoration or permanent rental targets. The WordPress verify command checks the campaign fields, not extra booking_fee_wording fields; check their history and the public pages separately.

## One-off text operations

    php artisan wordpress:updates preview --at="2026-12-28 07:00" --residence=4130 --field=booking_fee_wording --value="Temporary example" --restore-at="2026-12-29 08:00" --test
    php artisan wordpress:updates schedule --at="2026-12-28 07:00" --residence=4130 --field=booking_fee_wording --value="Temporary example" --restore-at="2026-12-29 08:00" --test --by=Jason --confirm=CODE

These illustrate syntax only. Include --at on preview too when scheduling. A value replaces the entire raw field, including HTML, so never paste the example over a real notice. Use --null instead of --value to request JSON null. Tests require a restore time and write to the real site when approved. ACF must confirm an actual null; blank text and a missing response field are not treated as null. Do not plan overlapping edits on the same field. Campaign-owned messages cannot be edited by the generic path.

    php artisan wordpress:updates history --residence=4130
    php artisan wordpress:updates show --id=42
    php artisan wordpress:updates restore --id=42 --confirm=42 --by=Jason --at="2026-12-30 09:00"
    php artisan wordpress:updates cancel --id=43 --confirm=43 --by=Jason
    php artisan wordpress:updates run

Use actual IDs. Restore applies immediately if --at is omitted; otherwise it replaces that manual row's scheduled restoration. Cancel only applies to pending activation. Run processes all due text work, not the numeric campaign. The scheduler also runs it as part of reconciliation. Inspect the linked restore_of row, not just the original confirmed status. An edit in WordPress between preview and delivery or before restoration raises a conflict and is not overwritten. Reads and writes are separate REST calls, not an atomic WordPress transaction.

## Evidence

wordpress_updates records Laravel ACF submissions from campaign changes, the retired tests and legacy text flow, CLI edits and room offline writes. A local-only availability toggle that does not send a WordPress request is not a WP update. No WordPress editor tracking or retroactive evidence. Older rows in booking_promotion_snapshots / original shared files remain the baseline for past campaigns; a previous string cast cannot be reversed into proof of null.

Check before_value, requested_value, after_value (scalar JSON), status, actor, attempt/confirmation times, campaign, endpoint and restore_of. A SQL NULL after_value means no confirmed value was returned; JSON null is recorded as the literal text null. A planned edit is not proof of a POST. A conflict has no new write. Sending/unconfirmed means check the remote field before retrying. A follow-up GET can confirm an outstanding wording attempt without resending it. Failed and conflicting writes need operator review. Actor for server edits is the supplied staff/ticket label and OS account, not independently verified identity. Do not store secrets, credentials or applicant data in these fields. No automatic audit cleanup.
