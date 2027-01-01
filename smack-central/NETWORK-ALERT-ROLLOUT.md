# Network Alert rollout checklist

## Before any Central update: the forum

A Central update also replaces the forum's files on the live website. Update only to a tag that contains commit `b559bbf07`. An older tag would put the old forum file back without saying so. Check with `git merge-base --is-ancestor b559bbf07 <tag>`, which must succeed.

## First: the order that keeps Central reachable

The updater installed with 0.7.1053 copies the new Central code first and adds the new tables afterwards, in one request. Every new Central page reads `sc_admin_totp`. If that request stops half way, no Central page opens, including the one that would finish the update. (SS-2227) So, before the first update:

1. **Compare the live website with the repository.** That same old updater copies the whole `projects/snapsmack-ca` folder over the public website. Run `php tools/_build/render-snapsmack-ca-static.php <folder>` and then `php tools/_build/compare-snapsmack-ca-live.php <folder>`. Anything that exists only on the live site goes into the repository first. Pages that need a sign-in are not compared; check those by hand.
2. **Back up the Central database** and check the backup opens.
3. **Add the new tables to the Central database** by running `smack-central/schemas/sc-smackcent-canonical.sql` from the approved revision against it. It only adds what is missing.
4. **Prove the sign-in table is there.** Run this against the Central database:

   ```sql
   SELECT GROUP_CONCAT(column_name ORDER BY ordinal_position) AS found
     FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'sc_admin_totp';
   ```

   It must answer exactly `admin_id,secret,recovery_codes,last_step,enrolled_at`. An empty answer means stop: do not update the code.
5. Only then update the Central code. Later updates add their tables before copying code, so this order is needed once.

## Before release

- Reconfirm release authorization and the approved Central, website and receiver revisions.
- Create and verify current backups of the Central database before synchronizing its schema.
- Synchronize Central against the reviewed canonical schema before installing Central code. Check `auto_clear_hours`, `yellow_started_at`, `auto_cleared_through_receipt`, the signed enrollment and vote tables, the outbox and its delivery fields, and the receipt archive tables.
- Run the site's normal canonical schema update before enabling the new push receiver. Verify `snap_network_alert_receipts.message` exists on both standard and Fedistructure installs.
- Ship `902e029ed` and `bfa495643` together. The former must never be deployed alone. It does not persist the marker that prevents unsigned token changes after a verified registration.
- Confirm both production registration entry points load the same matching shared code. Check the worker schedule and its schema before enabling automatic Yellow.
- Keep the unused recipient-approval table in any existing Central database. Remove it only during separately authorized cleanup.

## Verify after an authorized rollout

- Confirm both Central status routes report the same current state and timestamp.
- Check opt-in, automatic signed enrollment, and verified push registration with an authorized test site. Existing registered receivers must stay eligible during transition.
- Check that legacy first registration and token rotation work until that identity completes a verified registration. Check that the unsigned path cannot replace a later verified token or recreate the subscription after opt-out.
- Confirm automatic and manual Yellow expire after the configured time from the start of the warning (24 hours by default). Further reports and escalation do not restart the clock. The next verified receipt can raise a fresh warning when the voting threshold is still met. The Central administrator can clear sooner.
- Check both delivery and polling in the receiver. Confirm the receiving site's alert history retains the clear message and reason.
- Verify that a managed restore re-proves its reporting identity and cannot undo an administrator revocation.

## Rollback note

If a verified site rolls back to an older client, Central keeps the verified subscription and token. The rolled-back site continues to receive pushes while it still holds that token. An older client cannot replace that token through the unsigned route. If it has lost the token, it must restore the previous token or run the updated client and verify again. Older clients ignore unsuccessful registration responses and cannot display the new explanation without updating.

<!-- ===== SNAPSMACK EOF ===== -->
