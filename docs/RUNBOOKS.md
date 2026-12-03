# Runbooks (Phase 7)

Everything here can be done from the Back Office screens (System, Integrations) or `php artisan`, never by editing the database.

## 1. Daily check (2 minutes)
1. **System → Service health.** Anything not green is listed at the top with a plain sentence. `php artisan ops:health` prints the same and exits 1 on a failure (use it in monitoring).
2. **Sites** table on that page: a site that is "not connected" or "behind live config" needs a call to the site.
3. **Integrations**: look for *changed since test*, failed tests, and any call in *unknown* state.

## 2. Backups and restore
- Nightly: `ops:backup --prune` runs from the scheduler (`php artisan schedule:work`, or cron `* * * * * php artisan schedule:run`). Files are encrypted with `APP_KEY`, listed under System → Backups & recovery.
- Set `BACKUP_OFFSITE_DISK` to a filesystem disk (S3, SFTP…) so every backup is also copied away from the server. Health warns until it is set.
- **Restore test** (monthly, or after any schema change): System → Backups → *Restore test*. It builds an empty database from the migrations, loads the backup and compares every table count. *Check file* only proves the file is intact and readable.
- **Real recovery**: install the same release → `.env` with the **same `APP_KEY`** → `php artisan migrate` on an empty database → copy the `.mentorbak` file and its `.meta.json` (from the server or the off-site disk) into `storage/app/private/backups/`, then `php artisan ops:restore backups/<file>.mentorbak` (dry run) and again with `--confirm` → Service health → compare yesterday's sales total. Tills keep their own journal and send what is missing; tell sites to open Publishing → re-download configuration.
- Targets (edit in `config/backoffice.php` → `ops`): newest good backup ≤ 26 h old (RPO), restore test ≤ 90 days old. The restore time (RTO) is whatever your last restore test took; write it down.

## 3. Integrations
- Lifecycle: Register → Settings → Credentials → Test → Switch on. Production needs a second person to switch it on (when the approval policy is on).
- **Rotate a credential**: Integrations → the integration → *Credentials* → new value. Old calls keep pointing at the version they used. Test again (the page flags it until you do).
- **Failed call (safe to repeat)**: wait until the shown time, press *Retry*. Retries are limited and back off with jitter.
- **Unknown call (payment, fiscal)**: do NOT retry. Look the transaction up in the provider's portal, then *Reconcile* with their reference, or as not processed.
- **Provider outage**: switch the integration off with a reason. History is kept. Tills fall back as described under "Offline" on the integration.
- **Uninstall**: erases stored credentials; the call history stays.

## 4. Diagnostics
- Every request has a correlation id (response header `X-Correlation-Id`, audit log, call log). System → Diagnostics finds everything with the same id, or a reference or text.
- *Download support bundle*: versions, health, queue, integrations (no credentials), terminals, recent errors. Secrets, card numbers and email addresses are masked.

## 5. Updates
1. Announce a window (System → Service health → Maintenance notice).
2. Back up and run a *Check file*.
3. Deploy the new release, `php artisan migrate --force`. Migrations must stay backward compatible: old tills keep sending the old format during rollout.
4. Service health must be green; then publish configuration changes in stages (Publishing). A bad package is undone with *Roll back*, which publishes the old snapshot as a new version.
5. Tills are never restarted from the Back Office.

## Data check failed (Phase 8)
1. Open **System > Data checks**, read the failing check and its examples.
2. `journal_balanced` / `trial_balance`: do not post anything manually. Find the document that produced the example entry; reverse it through its normal screen.
3. `sale_payments_vs_sales` / `refunds_within_payments`: look at the sale's till events (Diagnostics > search the order number). A `failed` event means a bad payload; fix at the till and resend.
4. `failed_pos_events`: the events are not in reports. Correct the cause, then ask the site to resend (same event ids are safe).
5. Record a defect in Go-live if it is not explained within the hour.

## Locked-out user
Wait 15 minutes or reset by an admin; the audit log shows `auth.failed` / `auth.locked` with the correlation id.
