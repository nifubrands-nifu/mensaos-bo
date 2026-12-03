# Go-live checklist (Phase 8)

The checklist lives in the app: **System > Go-live**. This file explains how to work it. Nothing here replaces the screen; the screen is the record.

## Rules
1. **Automated checks must all pass** (health, data checks, backups, migrations, no failed till events). They are re-run every time the page opens.
2. **Manual items need a named person each** (security, data, operations, compliance). At least two different people must sign.
3. **Defects**: any open **P0 blocks go-live and cannot be accepted** - fix and close it. An open **P1** must be accepted by someone other than the person who reported it, with a written reason. A new P0/P1 withdraws an existing approval.
4. **Approval** is the last step, by someone with `ops.manage`. It is audited.

## Before you start
- `.env` from `.env.production.example`: `APP_ENV=production`, `APP_DEBUG=false`, https `APP_URL`, secure + encrypted cookies, a real queue, an offsite backup disk.
- `php artisan migrate --force`, then `php artisan ops:health` and `php artisan ops:reconcile` - both must be clean.
- The scheduler is running (`* * * * * php artisan schedule:run`) and the queue worker is supervised.

## Evidence to attach to each manual item
| Item | Evidence |
|---|---|
| pen_test | Report reference and date; all High/Critical findings closed |
| secrets_review | Who has `integrations.secrets`; rotation date of each secret |
| access_review | Export of users, roles, site scope, reviewed and signed |
| restore_witnessed | `php artisan ops:restore <backup id>` (drill, no --wipe) run in front of a witness; record the row counts match |
| report_validation | Finance compared 3 business days of POS shift totals with Back Office reports; differences explained |
| migration_rehearsal | Migrate + rollback rehearsed on a copy of production data; timing recorded |
| offline_tested | Each till worked for a full shift with the network off; events synced with zero rejected |
| load_reviewed | `tools/load/sync_load.php` result against staging for peak order rate x 3 |
| runbooks_ready | On-call has read `docs/RUNBOOKS.md`; contacts filled in |
| rollback_plan | Written, includes the last good backup and who decides |
| tax_fiscal / privacy / employment_accounting | Sign-off from the responsible officer |

## Load test
```
php tools/load/sync_load.php --url=https://staging.example/api/v1/sync/events --token=SITE_TOKEN \
  --orders=5000 --batch=200 --concurrency=8 --p95-ms=800 --max-error-rate=0.001
```
It sends orders, then replays every batch and checks nothing was counted twice. Exit code 1 means a target was missed. Use `--dry-run` to see the plan. Run it against **staging only** with a test site token.

## Day-one watch
Check **System > Health** and **Data checks** at +1h, +4h and close of business. A failed check at any time is a reason to pause, not to wait for the nightly run.
