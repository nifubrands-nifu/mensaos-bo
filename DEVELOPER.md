# MensaOS Back Office: developer guide

Everything a developer or installer needs lives here. The screens of the Back Office carry no developer instructions; they are written for the people who run the business.
Related files: `docs/RUNBOOKS.md` (operations), `docs/GO_LIVE_CHECKLIST.md`, `docs/SYNC_CONTRACT.md` (the contract with the POS), `CHANGELOG.md`.

## 1. Install and run (local)
```
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite          # or configure MySQL / PostgreSQL in .env
# set BO_OWNER_EMAIL and BO_OWNER_PASSWORD (10+ characters) in .env: this creates the first owner
php artisan migrate --seed
php artisan serve --port=8001
php artisan test
```
Windows PowerShell: use `copy .env.example .env` and `type nul > database\database.sqlite`.
After an update: replace the folder (keep `.env` and `vendor`), run `composer install` if `composer.lock` changed, then `php artisan migrate` and `php artisan test`.
Tests never seed data into your database: they use the testing environment (in-memory SQLite). Migrations that back-fill existing rows skip themselves when `APP_ENV=testing`.

## 2. Connect a till (POS)
1. Back Office > Sites: add a site. Copy its token when it is shown (shown once; rotate it if it leaks).
2. On the POS first setup, connect with the System Admin credentials of the Back Office. The POS takes its seed and master data from the Back Office only.
3. Prepare, approve (a second person when the policy is on) and publish a configuration package. A till applies it on its next sync. Staff data flows live in the staff feed.
Manual POS settings, when needed: `POS_SYNC_URL`, `POS_SYNC_TOKEN`, `POS_TERMINAL_CODE` in the POS `.env`; `php artisan sync:run` in the POS (scheduled every minute).

## 3. Demo and test data
All of these are for demos and testing. Never run them on a live site unless you mean to (`demo:sales` asks for confirmation in production).
| Command | What it does |
|---|---|
| `php artisan db:seed` | Roles, the owner from `BO_OWNER_*`, base data. Safe to repeat. |
| `php artisan demo:seed` | Full historical demo: two sites, sales, inventory, purchasing, HR, finance, CRM, banqueting. |
| `php artisan demo:deep [--force]` | Deep layer: recipes, production, stock movements, till activity, finance and fixed assets, HR and CRM. `--force` loads every section again. |
| `php artisan demo:sales [--days=45] [--site=CODE ...] [--fresh]` | Demo trading history so the reports have data. `--days` 1 to 180. `--fresh` removes earlier demo sales first. With no sites it makes two demo sites. |
| `php artisan demo:clear` | Removes the demo sales history. |
| `php artisan demo:coverage [--empty]` | Lists every table with its row count; `--empty` shows only empty ones. |
| `php artisan stock:starter [--site=CODE]` | Books starter stock, production and recipes for the starter menu so sales take stock out. |
| `php artisan items:assign-places` | Gives every item and modifier group a production place (once, for set-ups older than compulsory places). |
Typical demo set-up: `php artisan migrate:fresh --seed`, `php artisan demo:seed`, `php artisan demo:deep`, `php artisan demo:sales --days=60`.
`BO_DEMO_STOCK` in `.env` controls demo stock behaviour.

## 4. Operations commands
| Command | Purpose |
|---|---|
| `php artisan ops:health` | Service health checks; exit code 1 on failure (use in monitoring). |
| `php artisan ops:golive` | The go-live gate: automated checks, missing sign-offs, open defects. |
| `php artisan ops:backup [--prune]` | Encrypted backup. `--prune` deletes backups past retention. |
| `php artisan ops:restore <file> [--wipe] [--confirm]` | Restore into an empty database (or `--wipe`). Without `--confirm` it is a dry run. |
| `php artisan ops:reconcile` | Recompute derived figures from the records and compare (journal, stock, sales, receipts). |
| `php artisan deployment:verify-ready [--json]` | Checks the deployment is ready. |
| `php artisan mentor:ensure-admin` | Creates or repairs the default administrator. |
| `php artisan license:refresh [--required]` / `php artisan update:check` | Licence and update checks (used when `BO_LICENSE_REQUIRED` is on). |
| `php artisan health:report [--show]` | Send or print the health summary. |
| `php artisan packages:auto` | Make Back Office changes live on the tills now. |
| `php artisan support:sweep` | Close expired support sessions. |
Real recovery, step by step, is in `docs/RUNBOOKS.md`.

## 5. Scheduled jobs
The server must run the scheduler: `php artisan schedule:work` (local), or this cron line: `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`. On Windows use Task Scheduler to run `php artisan schedule:run` every minute.
Scheduled: nightly backup (02:30) and reconcile (03:15), recipe costing check, tasks from templates (every 15 min), standing bills (05:00), booking messages (every minute) and deposit expiry (5 min), ticket release (every minute), till-quiet alert (5 min), compliance notices (07:30), support sweep, licence refresh, update check and health report (when licensing is on).
Also available by hand: `bills:generate`, `bookings:messages`, `bookings:expire-deposits`, `tasks:generate [--date=YYYY-MM-DD]`, `tickets:release`, `hr:compliance-notify`, `ar:run` (recurring invoices and overdue reminders), `ledger:vat-reclass`, `quickmenu:auto`, `loyalty:periodic`, `loyalty:birthdays`, `sms:check-balance`.

## 6. Environment settings
Set in `.env` (see `.env.example`). The ones that matter in production:
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...` (https is required: site tokens are bearer secrets), `APP_KEY` (keep a copy apart from backups; backups cannot be read without it).
- `DB_*` for MySQL or PostgreSQL. `MAIL_*` for email. `QUEUE_CONNECTION`, `SESSION_DRIVER`, `CACHE_STORE`.
- `BO_OWNER_EMAIL`, `BO_OWNER_PASSWORD` (first owner), `BO_ADMIN_URL`, `ADMIN_DEPLOYMENT_TOKEN`.
- `BO_LICENSE_REQUIRED`, `BO_LICENSE_PUBLIC_KEY`, `BO_LICENSE_SETUP_DAYS`.
- `BACKUP_OFFSITE_DISK` (a filesystem disk for off-site copies; health warns until it is set), `APP_RELEASE`.
- `BO_ALERT_TILL_QUIET_MINUTES`, `BO_MEMBER_APP`, `BO_MEMBER_SIGNUP`, `BO_MEMBER_TOKEN_DAYS`, `BO_PUSH_SUBJECT`.
- Purchasing rules: `PURCHASE_ALLOW_DISCOUNTS`, `PURCHASE_ALLOW_NEGATIVE_LINES`, `PURCHASE_AUTO_UPDATE_PRICE`, `PURCHASE_ADJ_AUTO_APPROVE_CENTS`.
Backup targets are in `config/backoffice.php` under `ops`.

## 7. Importing an existing POS menu
On the old POS run `php artisan sync:export-catalog`, then in the Back Office open Menu & price setup > Import from a POS and paste or upload the file. It is safe to repeat: nothing that exists is overwritten. Review categories and items, then publish a package.

## 8. Testing and quality
- `php artisan test` runs everything. Add `--filter=Name` for one test.
- Rules enforced by tests: every route is behind sign-in or a site token (public pages are listed in `tests/Feature/SecurityTest.php`); every changing route needs a named permission that exists in `config/backoffice.php`.
- Blade gotcha: a directive such as `@if` is not recognised straight after a word character (`holds@if(` breaks). Put a space before it.
- The till's rights catalogue is copied in `config/backoffice.php` (`pos_permissions`) from the POS `config/pos.php`. When a right is added on the POS, add it in both.

## 9. Help guide
The user guide is a separate project (`mentor-backoffice-help`): Markdown pages in `content/`, with `[[shot: file.png | description]]` screenshot lines. Its tests check links and that no screenshot name is used twice. Delete pages you removed from your copy, or stale files fail the test.

## 10. Build notes by phase
The notes below are the original phase-by-phase build notes, kept for reference.

Central configuration, sales register and reports for one or many sites. The POS is a separate, stand-alone application: it pulls
published configuration from here and pushes a journal of what happened. See `docs/SYNC_CONTRACT.md`.

## Phase 11a — what is here
**Platform.** Sites (each with its own token, timezone, currency), terminals reported by the POS, back office users with roles
(owner, manager, configurator, accountant, viewer) and site scope, an append-only audit log, and a setting for second-person approval.
**Sale Manager** (one generic editor driven by `config/entities.php`): payment types, deposit & withdrawal types, order types, void reasons,
currencies, exchange rates, service fee, local taxes, house accounts (complimentary / other). Rows are never deleted, only retired; edits
detect concurrent changes; effective-from/until and per-site scope are supported.
**Publishing.** A package is a numbered, checksummed snapshot: draft → approved (a *second* person when the policy is on) → published.
Published packages are immutable; rollback publishes an older snapshot as a new version. The Publishing screen shows what each site runs
and each terminal's acknowledgement. A configuration that cannot work (two base currencies, a payment type without a POS plugin id…) is refused with reasons.
**Sync API** (`/api/v1/sync`): config, ack, events, heartbeat. Idempotent by the POS's own event ids.
**Sales register & reports.** Built from the journal: filters, drill-down, CSV export, daily sales, by tender / order type / server, voids by reason,
till variances. Business date = close time in the site's timezone; currencies are never added together; a site-limited user can never see
or export another site's sales.

Not in this phase (see the specification roadmap): price lists, reprocessing sales by till shift, report builder, purchasing, inventory,
finance, HR, customers, system tools. Staff-to-pay house accounts follow each POS employee and arrive with HR.

## Run it
```
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite          # or configure MySQL in .env
# set BO_OWNER_PASSWORD (10+ chars) in .env
php artisan migrate --seed
php artisan serve --port=8001
php artisan test
```
Sign in, add a site (copy its token once), then in the POS `.env` set `POS_SYNC_URL`, `POS_SYNC_TOKEN`, `POS_TERMINAL_CODE`.
Prepare → approve (as a second user) → publish a package; the POS applies it on its next `php artisan sync:run` (scheduled every minute).

## Notes
- Production: serve behind HTTPS (site tokens are bearer secrets), use MySQL/PostgreSQL, run the scheduler on the POS, and back up this database.

## Price lists

Sale Manager > Price lists. Each list has a priority, optional days and time window (an earlier "to" than "from" means overnight), a default flag and effective dates, and can be limited to sites. The **Prices** button on a list opens a grid: one line per item, `sku, size, price` (leave size blank for none; pasting from a spreadsheet works). Removing a line retires that price. Prices are `list_price` configuration rows, so they are versioned, audited, published and rolled back with the rest of the package. The SKU must match the item's SKU on the POS.

## Price categories and order types

Sale Manager > Price categories: a named way of pricing (Standard, Staff, VIP) tied to one price list. On an order type, "Starts on price category" makes the POS open that type's orders on the category. Both are checked when a package is prepared: a category needs an active list, an order type needs an active category.

## House accounts

Sale Manager > House accounts now holds all three kinds: **Staff to pay** (names the employee as on the POS), **Complimentary** and **Other**. Sales > House accounts shows what each account was charged, repaid and owes, with a statement, from the POS journal. Paste a list of names there to create Staff to pay accounts in one go. Accounts made on the POS before it connected appear as "POS only" until a package adopts them. Repayments are still recorded on the POS (payroll deduction or cash); recording them here needs HR, in a later phase.

## Sales reports

Sales > By shift, By waiter, By item, By category, each with date and site filters and a CSV download. Item and category figures are line totals before bill-level discounts, service fee and tax. Sales that arrived before the POS sent SKU and category show as Uncategorised. Run `php artisan migrate` (adds `sale_lines`, `house_entries`; existing sales' lines are copied across).

## Catalog: categories and items

Catalog > Categories: every category has a **Parent category** dropdown listing all categories as a path (Drinks > Alcoholic > Beers), or Top level. A category cannot be put under itself or under one of its own sub-categories, names are unique within a level, and a category can be retired only when it has no active sub-categories or items. Catalog > Items: code = SKU, categories (any number), course, description, size scale and modifier groups by their POS code, and so on. Prices come from Price lists, matched by SKU. A package cannot be prepared while an item or category points at a missing or retired category. Catalog > Import from POS loads a menu exported with `php artisan sync:export-catalog` on the POS, once. No migration is needed for this phase.

## Tables and grids (DataTables)

Every table in the Back Office is a DataTable: search, click-to-sort headers, page length (10 to All) and paging. The sales register loads its rows from the server a page at a time (`/sales/data`), so it stays fast with years of sales. Tables are upgraded by `public/js/bo-tables.js`; add class `nodt` to a table to leave it alone. DataTables 2.1.8 is loaded from cdn.jsdelivr.net; to host it yourself (no internet from the server) put `jquery.min.js`, `dataTables.min.js` and `dataTables.dataTables.min.css` in `public/vendor/datatables/` and they are used instead. If neither is reachable the tables stay as plain tables.

## Automatic codes

Categories and items: leave the code blank and the next number is given (CAT-0001, CAT-0002… and ITM-0001…). A number is never reused, even after a row is retired; a code you type yourself is kept as typed. For items the code is the SKU, so you can still type a SKU of your own.

## Size scales and modifier groups (11i)

Catalog > **Size scales** and **Modifier groups** replace POS codes. A size scale is one size per line (`*` after the default); a modifier group has "must choose at least / at most" and one option per line as `Name | extra price | default`. Codes are automatic (SCL-0001, MOD-0001). Items now pick a scale from a dropdown and any number of groups from a list. A scale or group cannot be retired while an active item uses it, and a package cannot be prepared if an item points at one that is missing or retired. Renaming a size removes its old prices on the POS, so re-enter them on the price list. Import from POS now brings scales and groups too (run `sync:export-catalog` on a POS updated to 11i). Tests: `ScalesGroupsTest`, `CatalogTest`.

## Overview dashboard (11i)

The Overview now has KPI cards (sales today against yesterday, last 7 days against the 7 before, paid orders and average bill, sites reporting) and Chart.js charts: daily sales for 14 days, how guests paid, sales by site, top items and categories. Figures cover the sites the user may see and are shown in one currency (the one with most sales); other-currency sales are counted in a note and stay in Sales reports. Only users who may view sales see them. Chart.js loads from cdn.jsdelivr.net; to host it yourself put `chart.umd.min.js` in `public/vendor/chartjs/`. Without it the cards still show and the charts are hidden.

## Site menu (11j)

Catalog > **Site menu**: pick a site, untick items it does not sell, and type a price for items that cost something different there (`5`, or `Large=5, Small=3` for sized items). Saving creates availability and price-override rows scoped to exactly that site; unticking again or clearing a price retires them (nothing is deleted). Everything is a draft until a package is published; each POS then receives only its own site's rows. Rows that apply to several sites at once (made elsewhere) are flagged on the grid. A package cannot be prepared if a row points at an item that is missing or retired. Users limited to some sites see and change only those. Tests: `SiteMenuTest`.

## Movement types and order types now take effect on the POS (11k)

Deposit & withdrawal types (direction, needs reason / approval / reference) and Order types (price category, service fee on or off, needs a customer) are enforced by POS 11k and later. Check **Service fee applies** on each order type that should carry the service charge: an unticked box now removes it for orders of that type. "Needs a table" is stored but not enforced yet.

## Purchasing & stock, part 1 (12a)

Menu **Purchasing & Stock**. Run the new migration (`php artisan migrate`) first.

- **Suppliers** and **Stock items** (things you buy and count; separate from menu items) with unit and reorder level.
- **Purchase orders** follow explicit states: draft → submitted → approved → partially received → received, with reject (back to draft, reason), cancel (reason, only before anything is received) and close (a part-received order, reason). Only a draft can be edited. The maker cannot approve their own order while "second approver" is on in Settings. Every move is audited (who, when, reason) and shown in the order's history.
- **Receiving**: against approved orders only, in parts, never more than is outstanding, idempotent (each form carries a request key; a retry returns the first receipt), recorded with the delivery-note reference. Receipts write append-only **stock ledger** rows at the agreed cost.
- **Stock on hand** per site = sum of the ledger; low items flagged. **Waste** and **corrections** need a reason and cannot take stock below zero.
- New permissions: `purchasing.view`, `purchasing.manage`, `purchasing.approve`, `stock.receive`, `stock.adjust` (manager has all; accountant can view). Site scope is enforced for orders, receiving and stock.
- Not yet (next parts): requisitions, transfers between sites, stock counts, recipes/theoretical usage, supplier invoices.

## Purchasing & stock, part 2 (12b): counts and transfers

Run `php artisan migrate`. Menu entries **Stock counts** and **Transfers** under Purchasing & Stock.

- **Counts**: starting a count captures the expected stock of every active item at the site (one open count per site at a time). Counters enter what they found (blank = leave alone), submit, and a *different* person (while "second approver" is on) approves; only then are the differences posted to the ledger as `count` rows. If stock moved after the count started and the result no longer fits, approval is refused (STALE_COUNT): cancel and recount. Send-back and cancel need a reason.
- **Transfers**: draft → sent → received (or cancelled while draft). Sending removes the stock from the sender (refused if not enough on hand); the receiving site confirms what arrived, never more than was sent. A shortfall needs a reason and is stored on the line and audited; nothing is posted at the receiver for what did not arrive. Each step runs once (a repeat is refused, so nothing is booked twice).
- New permission `stock.transfer` (manager). Counts use `stock.adjust`. Site scope: the sender acts on the sending site, only the receiving site can confirm receipt.

## Purchasing & stock, part 3 (12c): recipes and theoretical usage

Run `php artisan migrate`. Menu entries **Recipes** and **Usage report** under Purchasing & Stock.

- **Recipes**: for each menu item, one line per ingredient: `stock code, quantity per item sold, size (optional)`. No size = every size. Saving replaces the recipe in one step, refuses unknown codes, zero/invalid quantities and duplicates (nothing changes on a refusal) and audits before/after text.
- **Usage report** (site-scoped): for closed sales between two business dates, the quantity each stock item should have used (sale quantity × recipe quantity, matching SKU and size), next to waste, count differences, receipts (stock entries by UTC date) and what is on hand now. Sold items that have no recipe are listed so the gaps are visible. Refunds are not netted off.
- Reporting only: a sale does not reduce stock by itself; counts and waste still decide the ledger.

## Purchasing & stock, part 4 (12d): supplier invoices

Run `php artisan migrate`. Menu entry **Supplier invoices**; enter one from a purchase order's page once goods were received.

- **Three-way match**: each invoice line is checked against the order and against what was received and not yet invoiced (void invoices free their quantity). Anything off is stored on the invoice as a difference: more invoiced than received, a unit price outside `invoice_price_tolerance_pct` (config, default 2%) of the order price, or a printed total that differs from the lines. Differences are flagged, never silently accepted.
- **States**: entered → approved, or disputed (reason) → approved; entered/disputed can be voided (reason). Approving an invoice that has differences, or a disputed one, needs a reason; the person who entered an invoice cannot approve it while "second approver" is on. Approved is final here: paying belongs to the finance part.
- One invoice number per supplier (a repeat is refused). Due date = invoice date + the supplier's payment terms.
- The index lists **approved, still to pay** invoices by due date with days late. Site scope and `purchasing.manage` / `purchasing.approve` are enforced in the service.
- Still open in Phase 4: requisitions (sites asking for stock) and supplier price lists.

## Finance, part 1 (12e): accounts, payments, supplier balances

Run `php artisan migrate`. Menu **Finance**: *Accounts & balances* and *Supplier payments*.

Scope decision (the guide leaves finance scope open): this is **operational bookkeeping**, not a general ledger. There is no chart of accounts or period close; tender/settlement reconciliation is the next part (12f).

- **Accounts**: cash, bank and petty-cash accounts with a currency (fixed once entries exist) and an optional site (blank = head office, visible only to users with every site). The balance is the sum of an append-only entry list and never goes below zero. Deposits, withdrawals (reason required) and transfers (two linked entries in one step, same currency, both active). A deposit or withdrawal can be reversed once, with a reason, by someone with `finance.approve`; transfers and payments are undone where they were made.
- **Supplier payment batches**: prepare (approved, unpaid invoices of one currency, none already in a batch) → approve (a different person while "second approver" is on) → pay (payment reference required, posts one withdrawal, invoices become *paid*) . Cancel (draft/approved, reason) releases the invoices; **void** (paid, reason) posts a reversal and returns the invoices to approved. Each step runs once; a repeat is refused.
- **What we owe suppliers**: owed (approved, unpaid), overdue and paid to date per supplier, site-scoped.
- New permissions: `finance.view`, `finance.manage`, `finance.approve` (manager: view+manage; accountant: all).

## Business overview (replaces the sales-only Overview)

The Overview is now a business dashboard with four sections, each with KPI cards and Chart.js graphs, shown only to people who hold the matching permission and only for their sites:

- **Sales** (`sales.view`): today and last 7 days with trend, paid orders and average bill, daily sales, tenders, sites, top items, categories.
- **Stock** (`purchasing.view`): active items, items at or below reorder level (with a "needs reordering" list), counts in progress, transfers on the way; charts of the lowest stock against reorder level and 14 days of stock activity (receipts, waste, counts and corrections, transfers).
- **Purchasing** (`purchasing.view`): open orders and their value, orders and invoices awaiting approval, goods received in 30 days; charts of orders by status, goods received per week, received by supplier.
- **Finance** (`finance.view`): cash and bank total, owed to suppliers, due in 7 days, overdue, paid in 4 weeks; charts of account balances, owed by supplier, supplier payments per week.

Money is shown in one currency (the most common among your active sites; other currencies are left out of the money figures). Without internet (or Chrome blocking the CDN) the figures still show and the charts are hidden; offline Chart.js can go in `public/vendor/chartjs/chart.umd.min.js`. Configuration status and site health follow under "Operations". Tests: `OverviewTest`, `WebTest`.

## Finance, part 2 (12g): provider settlements and reconciliation

Run `php artisan migrate`. Menu **Finance > Settlements**. Needs the POS from phase 11o to send payment references (without them, matching falls back to amount and time).

- **Import** a provider's statement (pasted or uploaded CSV with a header row; `provider_ref` and `gross` required; optional `kind` sale/refund/chargeback, `fee`, `settled_on`, `authorized_at`, `pos_reference`, `currency`). *Preview* shows new, already-imported, changed and error lines (with line numbers) and saves nothing. *Import* saves the new valid lines and matches them.
- **Matching**: by the POS payment reference when there is one; otherwise same POS payment type, same amount and a payment time within 36 hours of the authorisation (or up to 5 days before the settlement date when there is no authorisation time). Exactly one candidate = matched; none or several, an amount difference, a refund the POS does not show, and every chargeback = an exception with the reason. A POS payment can be matched to only one line.
- **Safe re-import**: a line already imported (same provider, reference and kind) is skipped; one that comes back with different figures is reported and left as it was.
- **Resolving**: *Try matching again* (e.g. after late POS data), *link by hand* to a POS payment number (differences stay visible as the variance), or *accept* an exception with a note (`finance.approve`). Each is audited.
- Sale time (POS payment time), authorisation time and settlement date are stored separately. Gross, fee and net are kept per line and totalled per import.
- **POS payments the provider has not reported**: per site, payment type and period, the POS payments no statement line accounts for.

## Finance, part 3 (12h): expense claims

Staff with `expenses.claim` raise claims (draft, submitted, approved or rejected, paid, void). Claimants see their own claims; `finance.view` users see all claims at their sites. Nobody decides on their own claim and a rejection needs a reason. Paying picks a financial account (same currency, enough funds) and posts one `expense` account entry; voiding a paid claim posts a reversal. The attendance list also shows how each clock was made (POS PIN or fingerprint reader) and whether the person was late against the published rota (`backoffice.hr.late_grace_minutes`, default 10). Run `php artisan migrate` first. See docs/HR_GUIDE_GAP_ANALYSIS.md for the HR guide comparison.

## Finance, part 4 (12i): bank statement reconciliation

Finance, Bank reconciliation: import a bank statement (CSV: date, amount or credit/debit, optional description, reference, balance) for a bank account, with a preview and per-line errors. Each line is matched to the account entry of the same amount posted within 5 days (a shared reference breaks ties); several or no candidates are left open. Open lines can be matched by hand, posted to the books straight from the line (bank charges, interest), or ignored with a reason; matches and ignores can be undone with a reason (approvers). Re-importing is safe. The account page shows book balance, last statement balance, entries not yet on a statement, lines not in the books and the unexplained difference. Run `php artisan migrate` first.

## People (13a): employees, documents, POS access

People, Employees and Titles & POS roles. An employee has a number (EMP-00001), job title, department, manager and one or more site assignments with dates. Status is explicit: pending, active, suspended, left (rehire needs an approver). Documents (contract, ID, permit, certificate...) with expiry and a retention date are visible only with `hr.documents`; opening a file is audited and a document cannot be removed before its retention date. POS access: give a person a POS role template (base role plus permission codes; only `hr.approve` edits templates or hands out manager-level ones) and a PIN (random, unique, shown once, kept only as hashes). A person can sign in only while active, inside their dates, assigned to the site today, on an active template, with a PIN; leaving or suspending removes access. Nobody can change their own status or access. The POS pulls the result from `GET /api/v1/sync/staff` (docs/SYNC_CONTRACT.md section 4). New permissions `hr.view`, `hr.manage`, `hr.approve`, `hr.documents`, new role `hr`; managers get view and manage. Run `php artisan migrate` first.

## People, part 2 (13b): leave, rota, attendance

**Leave:** types (paid or unpaid, days per year, may go below zero), a holiday list, and requests that count working days only (rest days from `backoffice.hr.rest_days` and the holidays are left out). Balances are the sum of an append-only ledger (annual grants, adjustments with a reason, days taken, reversals). Requests go requested, approved or rejected; cancelling an approved one returns its days. Approval needs `leave.approve` (managers and the hr role) and nobody decides on their own request. Requests are entered by someone with `hr.manage` on the employee's behalf.

**Rota:** People, Rota: a week per site in the site's own clock, open shifts to fill, availability, publish and copy-week. Blocked: inactive person, not assigned to the site that day, approved leave, overlapping shift (overnight included). Warned: unavailable, over `weekly_max_hours` for the week, under `min_rest_hours` between shifts. Changing or removing a published shift needs a reason.

**Attendance:** the POS sends `attendance.clock_in` and `attendance.clock_out` (docs/SYNC_CONTRACT.md) for people it got from this Back Office. Events can arrive in any order or twice. Managers can correct a clock time, void a record or add a missed punch, always with a reason; the clock's own time is kept and every change is an append-only row. Missed punches are listed. Setting `attendance_locked_until` (a date, used by payroll in 13c) blocks changes on or before that date. **Timesheets** give hours worked, overtime above the weekly limit, scheduled hours, no-shows and a CSV; **Labour & sales** shows sales per hour worked per site and day. The POS records no breaks, so none are deducted; check overtime rules against local employment law. Run `php artisan migrate` first.

## Payroll (13c): rate tables, pay runs, payslips by email

Payroll is calculated in the system. **No statutory figure is built into the code.** PAYE bands and reliefs, NSSF, SHIF and the housing levy are dated tables under *Payroll, Statutory rates*: you enter the figures from the official notice, name the source, and a second person approves them. A run uses the approved version in force on the last day of its month; an approved version never changes (add a new one with a later date). Each payslip keeps a copy of the rates, pay profile and employee details it used.

- **Set-up**: statutory rates (all four before a run can calculate), pay components (allowances/deductions), a dated pay profile per person (monthly or hourly, which statutory items apply, overtime multiplier, insurance premium), KRA PIN / NSSF / SHIF numbers, recurring pay items.
- **Run** (one per calendar month, finished months only): draft, calculated, approved, paid; or cancelled, or voided after approval. Calculation prorates joiners and leavers by working days, deducts unpaid leave, pays hourly staff from attendance (overtime above the weekly limit at the multiplier), and lists anything unresolved (no profile, missing clock-outs, negative net pay) as issues that block approval. One-off adjustments reset the run to draft so it must be calculated again.
- **Approval** needs payroll.approve and, when the policy is on, someone who did not prepare the run. It locks attendance up to the period end. **Paying** posts one entry on a financial account (same currency, enough funds); **voiding** a paid run posts the reversal.
- **Payslips** are emailed as the message body, once per payslip (resend is explicit), 100 per click, with sent / failed / no-address status kept per payslip. Set `MAIL_*` in `.env`. Payslips contain pay details in plain email; a password-protected PDF would need an extra library.
- **Exports**: payroll register CSV. The run page shows what to remit to each authority (employee and employer shares).
- Roles: `payroll` (view, manage), `accountant` (view, approve), owner. Payroll needs access to every site. Managers have no payroll access.

## Customers (13d): directory, consent, duplicates, merge

Service profiles, kept separate from marketing. Each customer has a stable ID (CUS-000123), a type (person or company), contacts (phone, WhatsApp, email, with a main one and a contact-person name for companies), and optionally a card number, language and notes.

- **Phone numbers** are stored normalised (digits with country code) so the same number matches however it is typed. A number without a country code gets `backoffice.customers.default_dial` (254).
- **Restricted data**: addresses, delivery instructions and notes need `customers.sensitive`; viewing them is audited. Customers are organisation-wide, not site-scoped.
- **Consent** is append-only (channel x purpose, with source, evidence, who and when). The newest answer counts; no answer means no (`CustomerService::mayContact`).
- **Duplicates**: same phone or email, or an identical name, listed for review; "not a duplicate" is remembered. **Merge** needs `customers.merge` and a reason: contacts and addresses move to the survivor, the old profile is kept (status merged, `merged_into_id`, full snapshot) so old references still resolve through `CustomerService::resolve()`. A merge can be undone until another is merged into the same survivor.
- **Data requests**: log export, correction or erasure requests, download a customer's data as JSON, and erase personal details (`customers.erase`; owner only by default). Erasure keeps the ID and blanks the rest, and cannot be undone.
- **Import/export**: CSV with a preview that lists every row's result; rows matching an existing phone, email or card are skipped with the reason; the apply step re-checks.
- **Retention review** lists customers with no activity for `backoffice.customers.retention_months`. Activity is not recorded yet: it will come from POS sales once customers sync to the POS (a later step), so until then the list shows customers by creation date.
- Roles: managers can view, manage, see sensitive data and merge; the accountant can view; only the owner erases.

## Pricing tools (11m)

- **Bulk change** (Price list > Prices): raise or lower by a percentage or an amount, optionally only for SKUs containing given text and/or one size, with rounding (none, 0.05 … 10). *Preview* lists every price old → new and changes nothing; *Apply* saves through the normal price save and writes a `prices.bulk` audit entry. A change that would push any price below zero is refused whole.
- **Items without a price**: the Prices page lists active items that have no price on that list.
- **Overlap detection**: two active, non-default price lists with the same priority, overlapping days/times (overnight handled), overlapping sites and overlapping effective dates make the package build fail with a message naming both lists. Different priorities are fine.
- **Price schedule** (Sale Manager > Price schedule): days × active lists with windows, priorities, effective dates and any conflicts.
- No migration and no POS change.

## Reprocess sales by till shift (11l)

Sales > **Reprocess by shift** (permission `sales.reprocess`, given to owners and managers): search closed sales of a site by shift, date, order number or waiter, tick the ones rung under the wrong shift, choose the shift they belong to and **Preview**. The preview shows, per shift, how many sales, how much in total, and how much cash and other tenders it gains or loses, and warns when the target shift is already closed. **Apply** needs a reason, moves each sale and its payments to the new shift, writes one log row per sale (`sale_reprocessings`: from, to, who, why) plus an audit entry, and never touches amounts. Each request carries a key, so sending it twice changes nothing; a sale already in the target shift is skipped; a later POS event repeating the old shift cannot move a corrected sale back. This corrects the Back Office's view (reports by shift, register); the POS's own till close figures are not rewritten. Run `php artisan migrate`. Tests: `ShiftReprocessTest`.

Not built yet from the specification: exchange-rate use at sale time. The POS has no foreign-currency tender, so rates are stored and published but nothing converts with them until that tender exists.

## Item master and costing (14a)

- **Item master**: item type, nested groups (6 levels, loop-proof), accounting categories, allergens, tags, tax code, quick code, markup and fixed price, shelf life, weight, losses, per-storage min/max levels (blank = no control; zero is a level), packing units with one receiving unit, barcodes, scale barcodes (prefix 20 weight / 21 piece, set in Settings), supplier product mapping.
- **Group editing**: push markup, category, tax code and levels down to every item in a group and its subgroups, either filling blanks only or replacing.
- **Storages**: several per site (store, kitchen, bar), one default, responsible employees. A storage holding stock cannot be switched off.
- **Costing**: moving weighted average cost per storage and item, kept by the stock ledger itself. Receipts blend in; stock leaving goes at the average; a receipt after a zero or negative balance sets the cost. Transfers carry the sender's cost. `CostingService::rebuild()` replays the ledger.
- **Negative stock**: Settings > Negative stock. Even when allowed, only roles with `stock.negative` may take stock below zero.
- Run `php artisan migrate`: it creates a default storage per site, assigns old ledger rows to it and replays balances.
- Limits for now: counts and transfers still work at site level on the default storage (per-storage in 14c).

## Recipes and production (14b)

- **Dated recipes**: every change is a version with a start date and a reason. A new version applies from its date; sales before it keep the earlier recipe, and the Usage report picks the version in force on each sale's business date. A first recipe covers all past sales; later versions cannot start in the past. Saving the same text again changes nothing; saving on the same day replaces that day's version (audited before and after).
- **Production recipes** for semi-finished items: ingredients of one batch plus what a batch makes. Loops (A in B in A) are refused. Ingredients can themselves be semi-finished.
- **Cost, allergens, nutrition**: each recipe page shows cost per portion (from stock cost, else last purchase, else estimate; semi-finished items cost through their own recipe), food cost against list prices, the allergens of every ingredient (carried through semi-finished items), nutrition (per 100 g/ml on each stock item) and net weight after cold and heat losses.
- **Where used**: which menu items and semi-finished items contain an ingredient today.
- **Production page**: make a batch from its recipe, cook (one item to one measured result), cut/apportion (one item to several, cost split by weight or by shares), and record substitutions. Each posts at once in one transaction, moves cost, takes an idempotency token from the form, respects the negative-stock setting, and is voided with a reason (only while what it made is still there). Usage report gets columns for produced, used in production, used as replacement and replaced.
- Run `php artisan migrate` (existing recipes become version 1 from the beginning).
- Sales still do not deduct stock; recipes feed reports and costing only.

## Purchasing and inventory documents (14c)

- **Landed costs** (Landed costs page): freight, duty or handling added to a goods receipt, spread over its lines by value or by quantity (odd cents go to the biggest line). The amount is added to the value of the stock on hand as a `revaluation` ledger row (quantity 0), so the average cost rises and `CostingService::rebuild()` reproduces it. Value for stock already used is recorded as "not applied". Void takes the same value back.
- **Supplier terms**: payment delay plus an optional payment weekday set the invoice due date. **Price control** per supplier against the agreed price on the supplier's product list: off, warn, refuse above, refuse any difference (checked when an order is saved).
- **Returns to suppliers**: draft, post (stock leaves at average cost, credit fixed, optional credit note number), void (stock returns at that cost), cancel a draft. Second person posts when "require second approver" is on.
- **Write-offs**: reason codes, draft then posted (second person), valued at average cost, posted as waste so waste reports include them; void puts stock back.
- **Transfers between storages** of one site: immediate, cost travels with the stock, void while the stock is still in the receiving storage. Counts can now be for one storage (blank = whole site).
- **Cost corrections**: stock that left while the balance was empty or negative is flagged `provisional`; once a real cost exists, "Record corrections" writes one correction per movement (the extra or lower cost of sales). Stock and the ledger are untouched; each movement is corrected once.
- **Supplier statements**: invoices, posted returns and paid payment batches in date order with opening and closing balance, CSV download, scoped to the user's sites.
- **Document numbers** are gap-free per type and site (RTS-AAA-000001, WOF-, STR-).
- Run `php artisan migrate`. Not in this phase: requisitions and supplier price lists, and purchasing discrepancy reports (these come with the reports in 14d).

## Stock and purchasing reports (14d)
Reports at `/stock-reports` (needs `purchasing.view`, site scope applies): stock balance (below min / above max / negative), turnover (opening, receipts, usage, waste, closing, with values), movements, cost change, ABC/XYZ, unsaleable stock, purchase discrepancies, supplier rating, purchase prices.
- The report builder lets you choose columns and sort order and save the result. Saved reports are private to the owner unless shared; only the owner can edit or delete. Saved filters never hold dates, so a saved report always runs for the period you pick.
- Every report exports to CSV; cells starting with `= + - @` are prefixed so spreadsheets cannot run them.
- "Past storage life" is not batch based, "unsaleable" means no usage in N days.
- Untested here: run `php artisan migrate` and `php artisan test`.

## Module arrangement
The side menu follows the Modules document: Purchase Manager, Inventory Management, Stocklist, Finances (`config/modules.php`). Each item shows only if the user holds its permission. Items not yet built show as "planned" on the Module map (`/modules`) and have no link. Add a screen by giving its item a route.

## General ledger and financial statements (14e)
Double-entry books under Finances: **Journal**, **Chart of Accounts**, **CF Items**, **Accounting Periods**, **Trial Balance**, **General Ledger**, **Balance Sheet**, **Profit & Loss**, **Cash Flow Statement** and **Ledger Checks**.

**Rules**
- An entry is lines that balance to the cent, dated in an open month. Entries are append-only; a mistake is reversed by a mirror entry (once; a reversal cannot be reversed).
- Manual journals need a reason. With the second-approver policy on they stay *pending* (not counted) until someone else approves; rejecting needs a reason.
- Closing a month (only after it has ended; no pending journals in it) stops all posting into it. Only the latest closed month reopens, with a reason. A document dated in a closed month posts into the current month with a note, so a closed month never changes.
- Permissions: `accounting.view` (read; managers have it), `accounting.post`, `accounting.manage` (chart and CF items), `accounting.close`. Users limited to some sites see only entries whose lines are all on their sites and cannot post system entries.

**Posting from the business** (Journal → *Post now*, needs all-site access; safe to run again, each source posts once)
- Stock movements, at the cost the stock ledger carries: receipts against *goods received not invoiced*, waste to *waste*, counts and adjustments to *count differences*, production and transfers to a clearing account, revaluations (landed costs) to *stock revaluation*. Movements with no cost are skipped and counted.
- Cost corrections (14c): the extra cost of stock that left before a real cost existed goes to the same account as the original movement and out of inventory.
- Approved supplier invoices: goods-received cleared at the received cost, price differences to *purchase price differences*, the invoice total to *accounts payable*.
- Cash and bank entries: openings, supplier payments (against payables), expense payments (category account and VAT), salary payments (against net pay owed), transfers (clearing), and reversals. Deposits and withdrawals go to *suspense*: classify them with a journal.
- Payroll: an approved run accrues salaries and employer costs against PAYE, NSSF, SHIF, housing levy, other deductions and net pay owed; a voided run reverses it.
- Sales by site and day: revenue, discounts and VAT against what customers paid by tender (cash, card, mobile, other). If a day changes after it was posted (refund, late payment) the difference posts as a new entry, never an edit.

**Statements**: trial balance, P&L (revenue, cost of sales, staff, operating), balance sheet (profit kept is computed, so no year-end close is needed), cash flow by the direct method using each account's CF item (cash that moves against an account with no item shows as "Not classified"), and CSV for each.

**Limits (stated plainly)**
- Cost of sales is stock-take based, because the stock ledger records no sale-driven usage: it appears as count differences and waste, not as theoretical usage per sale. COGS from recipes is not posted.
- Single currency per ledger: no revaluation or exchange differences. Amounts are not converted.
- Landed cost lands in *stock revaluation* and card or mobile settlements arrive in *suspense*; reclassify with a journal. No bank reconciliation postings, budgets or fixed assets.
- Cost "Post now" posts up to 1,500 stock movements per run; run it again for the rest. Sales are posted for the window you choose (default last 62 days).
- Untested here: run `php artisan migrate` and `php artisan test`.

## Customer programmes (15a)
Corporate accounts, loyalty, vouchers and gift cards. All balances are append-only ledgers; the till asks the back office (online) for anything that spends value and every call carries an idempotency key, so a retry returns the first answer.
- **Corporate accounts** (`/programs/accounts`): company customers only; credit limit, offline limit, terms, authorised people with cards and per-transaction limits. Holds (24h) count against the limit. Account tenders on closed orders become charges (`syncCharges`), later refunds/voids post differences. Payments go through a finance account entry; statements and ageing are on screen and CSV. Closing needs a zero balance.
- **Loyalty** (`/programs/loyalty`): versioned rules by effective date (no past start except the first), tiers by points earned in the last 12 months, difference-based accrual (refunds/voids take points back), excluded tenders, redeem by key, oldest-first expiry.
- **Vouchers** (`/programs/vouchers`): amount or percent, window, min spend, max uses, optional customer, batch issue up to 500, CSV, void with reason.
- **Gift cards** (`/programs/cards`): Luhn numbers, optional PIN, load, redeem, refund, adjust, void (writes off balance), expiry. Global across sites.
- **Ledger**: gift card liability and customer receivable post to the GL; breakage on expiry/void/write-off. Two new checks compare the GL with the programme ledgers.
- Permissions: `accounts.manage`, `loyalty.manage`, `vouchers.manage`; viewing needs `customers.view`.
- Merge/erase of a customer is blocked while they hold an account, points, active vouchers or are an authorised person.

Limits: loyalty liability is not posted to the GL; a gift card sold must not also be rung as a POS item (activation is the sale); gift card/voucher/loyalty redemption needs the BO online (offline, only an account's offline limit applies); statements are not emailed; single currency.

## Banqueting, reservations and events (15b)
Menu: **Banqueting** (Calendar, Reservations, Events, Setup). Permissions: `bookings.view`, `bookings.manage` (reservations and events, quotations, confirm, complete, cancel), `bookings.finance` (deposits, payments, refunds, waiving a deposit, invoicing; accountant and owner), `bookings.setup` (venues, packages, rules). Everything is scoped to the user's sites.
- **Venues and rules**: venues per site with seated/standing capacity; packages (menus and services with a price, VAT and per-guest flag) to drop into quotations; rules for deposit percent, VAT, quote validity, the party size above which a reservation waits for approval, largest party, standard stay.
- **Reservations**: `requested → confirmed → seated → completed`, plus `cancelled` (reason) and `no_show` (only after the time). Capacity of a venue is checked under a lock, so the last seats cannot be sold twice; an event holding the venue blocks it. Dates and times are typed in the site's timezone and stored in UTC. A repeated form (same key) makes one booking. Linked to the customer by number when given.
- **Events**: `enquiry → quoted → confirmed → completed → invoiced`, plus `cancelled`. Lines are free while enquiry/quoted; issuing a quotation snapshots them (versioned, valid for N days), and changing a quoted event withdraws the quotation. A quotation holds the venue; two events cannot hold the same venue at overlapping times. Confirming needs the deposit in, or a reason from someone with `bookings.finance`; after that the quotation is the contract (move with a reason, raise the guaranteed head count, change notes). The invoice bills the larger of the guaranteed and counted guests.
- **Money**: deposits and payments are finance account entries plus an append-only event ledger (reverse once with a reason; refund; cancelling with money held must refund or keep it). The invoice applies what is held; any rest is paid first or, for an account customer, charged to the corporate account within its limit. One invoice per event.
- **Ledger**: money held posts to a new *Event deposits* liability; the invoice moves it to *Banqueting and events* revenue and VAT; a deposit kept after cancelling goes to breakage. A new check compares the liability with the event ledgers.
- **POS**: `GET /api/v1/sync/bookings` (today's and tomorrow's reservations, confirmed events, venues; no phone numbers or money) and `POST /api/v1/sync/reservations/seat`. `order.closed` may carry `event` (the event number) to link an order to its event.

Limits: invoices are not voided (correct by credit note on the account or a refund before invoicing); the invoice is for the quotation only, drinks and extras rung at the tills are linked to the event for reporting but not billed on it; no guest emails or reminders; no waiting list; single currency.

## Requisitions and supplier price lists (16a)
- **Supplier price lists** (Inventory → Price Lists): agreed prices per base unit with a start date and optional minimum quantity and the supplier's code. A list moves `draft → submitted → approved` (`purchasing.manage` drafts, `purchasing.approve` approves; a second person when "require second approver" is on); rejected and cancelled lists stay on record. An approved list is never edited: it is *ended* with a reason, or a new list is made (copy with a percentage change). The price in force for a supplier and item on a date is the latest approved list that has the item, has started and has not ended, so a newer list that omits an item leaves the older price in place. Purchase-order price control (warn, refuse above, refuse any difference) uses it first and falls back to the price noted on the item ("Supplied goods"). CSV import checks every row and lists problems by row number; nothing is saved unless every row is good, and a good file becomes a draft. CSV export, a supplier-by-supplier comparison on any date (cheapest marked) and a price history per item are included.
- **Requisitions** (Inventory → Internal Transfer): a site asks another site for stock. `draft → submitted → approved → fulfilled`, or `rejected` / `cancelled` with a reason. The supplying site approves and may grant less than asked (with a reason); fulfilling creates and sends a normal stock transfer, so the asking site books the receipt on the transfers screen. If the stock is not there, fulfilling fails and the requisition stays approved. Permissions: `requisitions.view`, `.manage` (asking site), `.approve` (supplying site); fulfilling also needs `stock.transfer`. Both sites' managers see the requisition; nobody else does.

Limits: list prices are per base unit (not per packing unit); no automatic fill of purchase-order lines from the list yet (the list checks, it does not fill); a requisition has no partial or repeat fulfilment (one transfer per requisition); no recurring requisitions.

## Currencies and exchange rates (16b)

Where: Finances → Setup → Exchange Rates and Currencies; Finances → Reports → Sales in Reporting Currency. Permissions reuse finance: `finance.manage` enters, imports, withdraws and converts missing sales; `finance.approve` approves, rejects, ends rates and sets the reporting currency and rules.

- **Currencies** (`currencies` table): code, name, symbol, decimal places. Separate from the currency entity in the POS config package, which says what the till sells in. Decimal places cannot change once a sale or rate uses the currency; the reporting currency cannot be deactivated.
- **Rates**: "1 base = rate quote", kind (reference/buy/sell), start and optional end, entered in the rate time zone (setting, default Africa/Nairobi) and stored in UTC. A rate is pending until a second person approves it (`require_second_approver`; own rates give SELF_APPROVAL). Approved rates are never edited, only ended (from now on, with a reason). A rate holds from its start (inclusive) to its end (exclusive); the newest start wins. A rate may be used the other way round; there is no chaining through a third currency. A move over `fx_max_move_pct` (20) from the rate in force needs a note. Start must be within the last 7 days and the next year.
- **Exact arithmetic**: rates are stored as integers (x 10^8, below 100,000) and conversion uses decimal-string maths with one rounding at the end (half up, half to even, or down). No floats.
- **Sale snapshot**: when `order.closed` arrives and a reporting currency is set, the sale is converted once: same currency (`same`), the till's own rate if it sent a valid `fx` for this pair (`pos`), otherwise the approved rate at closing time (`bo`), otherwise `missing` with a note. The sale keeps rate, rate id, direction, rounding, converted total and tax. A repeated event keeps the rate; a corrected total follows the stored rate. Later rates, a changed rounding rule or a changed reporting currency never alter existing snapshots. A conversion error never loses the sale.
- **Missing rates**: listed on the report. "Convert now" converts sales with no snapshot in a date range (at most 92 days, your visible sites only), needs a reason, is audited with counts, and never touches sales already converted. Approving a rate does not convert anything by itself.
- **Import/export**: CSV `base, quote, rate, effective_at` (+ `kind, expires_at, note`); every row is checked, nothing is saved if any row fails, good rows become pending imported rates. Export is protected against spreadsheet formulas.

Limits: the general ledger is not revalued and is still posted in each site's own amounts; no triangulation through a third currency; rates are global, not per site; the till rate is trusted as the transaction fact and only flagged when far from the approved one; decimal places are held in the BO currency table, not read from the POS config entity; maximum rate 99,999.99999999. Untested: run `php artisan migrate` and `php artisan test`.

## List of Orders filters (17b)

Purchasing → List of Orders now filters by stores, suppliers, state (Scheduled = draft/submitted, Expected = approved/partially received, Delivered = received/closed, Canceled), exact status, created-between dates, order number, and problems (*Late delivery*: approved or partly received and past its expected date; *Send before time expires*: not yet approved and the expected date is today or past). Columns can be switched on/off, active filters show as removable chips above the table, and site scope can never be widened by a filter. There is no cut-off time or order type per supplier yet, so DC orders and internal transfers are not offered. Detail (items, history) and Supplier Rating already exist.

## Admin & plugins (Phase 7)

- **Integrations** (`/integrations`): catalog of adapters (payment, fiscal, accounting, payroll, messaging, delivery, PMS, loyalty, device agent) with declared capabilities, auth, offline behaviour. Lifecycle: register → settings → credentials → test → switch on → rotate credentials → switch off → uninstall. Credentials are encrypted (app key), write-only, versioned (rotation keeps old versions readable for old references; uninstall erases them). Switching on needs a passing test of exactly the current settings/credentials/environment, and in production a second person. Addresses must be https and not private/loopback. Every call carries a correlation id and idempotency key; idempotent operations retry with bounded jittered backoff; payment/fiscal operations that lose their answer become **unknown** and are reconciled by a person, never retried. Permissions: `integrations.view/manage/secrets/enable`.
- **System** (`/system/*`): *Service health* (app, database, migrations, queue, sync, terminals, integrations, backups, storage, per-site config version and backlog, maintenance notice), *Backups & recovery* (encrypted logical backups, checksum, optional off-site disk, retention, file check, real restore drill into a scratch database), *Diagnostics* (search by correlation id or text, redacted; support bundle). Permissions: `ops.view/manage`. Artisan: `ops:backup [--prune]`, `ops:health`; nightly backup is scheduled. See `docs/RUNBOOKS.md`.
- **Correlation ids**: `X-Correlation-Id` is accepted (if 8–40 safe characters) or generated for every request, written to the audit log and returned.
- Limits: the HTTP driver is generic (POST `{base_url}/{action}` with bearer credential); real provider adapters bind `IntegrationDriver`. The POS's own payment plugins are unchanged. Backups are logical (no binary columns). The restore drill needs the migrations to run on SQLite. Webhook verification is declared by adapters but each adapter must implement it. Terminals' printer/payment health is only visible as far as they report it in heartbeats.

## Hardening (Phase 8)

- **Security**: headers on every response (nosniff, frame deny, same-origin referrer, no-store for signed-in pages, HSTS on https); per-account login lockout (5 failures / 15 min, audited); no public `storage/` route. `SecurityTest` audits every route for auth and a known permission.
- **Data checks** (System > Data checks, `ops:reconcile`, nightly 03:15): journal balance, trial balance, stock vs ledger, payments vs sales, refunds within payments, gift card/loyalty/voucher limits, receipts vs lines, failed till events. They recompute from append-only records.
- **Go-live gate** (System > Go-live, `ops:golive`): automated checks + named sign-offs by two or more people + defect register. See `docs/GO_LIVE_CHECKLIST.md`.
- **Sync**: refunds are stored as rows so arrival order cannot lose them; malformed events are rejected or kept as `failed`, never a 500. See `docs/SYNC_CONTRACT.md`.
- **Load/replay tool**: `tools/load/sync_load.php`.
- **Migrations**: `MigrationsTest` requires `down()`, forbids drop/rename in `up()` without `// contract-ok` (expand-only), and rehearses migrate + rollback.
- Production env: `.env.production.example`.
- Untested here: run `php artisan migrate` and `php artisan test`.

## Table numbering and logos

- **Sale Manager > Floor & table numbering**: one row per dining area: prefix, first number, count, padding, seats, shape, optional flag/urgent minutes. `T` + 1 + 12 + width 2 gives T01–T12. No two active sections may number the same table at the same site. Published in the package; the POS creates missing tables and never renames, moves or deletes existing ones (tables outside the run are kept and reported as a warning on the till).
- **Settings > Logos**: a Back Office logo (sign-in page and menu) and a POS sign-in logo. PNG/JPEG/WebP only (checked by content, never SVG), up to 200 KB, 32–2000 px, audited. The POS logo is part of the next package (diff shows "Logos"), so it follows the same approval and rollback as other configuration.
- Untested here: run `php artisan migrate` and `php artisan test` (new: `TableNumberingAndLogoTest`).

## Online reservations (Phase 9)

- **Banqueting > Online booking** turns on the public page `/book/<SITE CODE>` per site: opening hours, last seating, time step, stay, seats at one time, largest party, notice, days ahead, closed days, auto-confirm or "Requested" for staff.
- Guests choose party size, date and a time the system offers (seats left = seats at one time minus live reservations that overlap, whatever their source). The last check runs again under a lock when they book, so the last seats cannot be taken twice. Double-sent forms make one booking.
- The guest gets a secret link (only its hash is stored) to see or cancel the booking, until the cut-off. Rate limits, a honeypot and validation protect the public routes; they are the only routes without sign-in, and `SecurityTest` lists them by prefix.
- Bookings reach the POS host stand within a sync interval; arrivals, seatings, cancellations and no-shows at the till come back as `reservation.synced` events. See `docs/SYNC_CONTRACT.md`.
- Not done: no confirmation email or SMS (the guest sees the link on screen); no deposits online; a guest changes a booking by cancelling and booking again.
- Untested here: run `php artisan migrate` and `php artisan test` (new: `OnlineBookingTest`).

## Guest messages and deposits (Phase 9b)
- **Confirmations**: online bookings send email, SMS and WhatsApp (the guest ticks which; the site switches channels on under Online booking). Messages are queued, retried with back-off, and every one is listed under Guest messages with its status and a resend button. A message whose result is unknown is never repeated automatically. Reminders go out `reminder_hours` before the booking. Run `php artisan schedule:work` (or a cron for `schedule:run`); it runs `bookings:messages` each minute and `bookings:expire-deposits` every five.
- **Providers**: email uses the server mail settings. SMS and WhatsApp use the new `sms` and `whatsapp` integrations (Integrations screen: register, set base URL and sender, add the API key, test, enable). They post `{base_url}/send`; a provider with another API needs its own small adapter. WhatsApp business messages usually need approved template names (set per message under Online booking).
- **Deposit rules** (Deposit rules screen): by weekday, date range, time window, area and party size, per guest or flat, optional cap, hours to pay, and refund policy (always, until N hours before, never). Highest priority wins, then the most specific; an amount of 0 exempts a case. The ask and the terms are copied onto each booking.
- **Lifecycle**: due -> paid -> (refund due | forfeited | refunded), or lapsed when unpaid in time (the table is released), or waived. Cancelling by the guest follows the booking's terms; staff cancelling is always refundable; a no-show forfeits. Money is recorded by staff (permission `bookings.finance`) on the reservation in an append-only ledger.
- Limits: no live payment gateway, so deposits are paid by the instructions you give the guest and recorded by hand; reservations staff create here do not get automatic deposits or messages (use "Send" on the reservation); a channel without a working provider shows failed messages.

## Reports and analytics (Phase 11)
Sales → **Reports & analytics** (`/reports`) is the Back Office home of the POS reports, built from what the tills sync. 23 reports in six groups: the analytics dashboard (net revenue, orders, average order, guests with change against the previous period, daily trend with a dashed previous-period line, hourly profile, payment mix, order types, top items, sites), daily summary, revenue by payment type / hour / weekday (with a weekday-by-hour heat table) / site / waiter, order types, orders by payment, item sales by item, category or size, discounts, voids and refunds, shifts and cash variance, cash movements, house and staff accounts, account registry, and attendance.
- Filters: date range with presets, site (only the person's own sites), currency (amounts are never added across currencies), and a compare-with-previous-period switch. Hours and weekdays use each site's own time.
- Charts use Chart.js (local `public/vendor/chartjs/chart.umd.min.js` if present, otherwise the CDN); each chart has a PNG download. Tables can be printed or saved as PDF from the browser.
- Export: CSV and Excel (.xlsx, needs PHP's zip extension) with one sheet per table; cells that start like a formula are neutralised. Needs `sales.export`; every export is written to the audit log (`report.exported`). Viewing needs `sales.view`.
- Also here: tips and contributions, written-off items, item consumption, staff meals, chef production and fiscal receipts. The tills now sync these (`tip.*`, `writeoff.recorded`, `kitchen.prepared`, `fiscal.receipt`: see docs/SYNC_CONTRACT.md); a till on an older release leaves them empty. Run `php artisan migrate` for the four new tables.
- Demo data: `php artisan demo:sales --days=45` pushes believable trading through the same ingest the tills use (two demo sites are created if none exist); `--fresh` replaces earlier demo data, `php artisan demo:clear` removes it. Demo rows live in the id range from 9,000,000, so real sales are untouched.

## Audit pass (reports)

Static review only. Checked: site scoping, export permissions and audit, formula neutralisation, refunds off net, replayed events (`Audit9ReportsBoTest`). The `write_offs.by` column is only ever written and read through the query builder, so it needs no rename. Run `php artisan migrate` and `php artisan test`.

## POS look and feel (Phase 13)

Everything about how the POS looks is set here and travels to the tills in the published package.

- **Catalog > Categories / Items**: a *button colour* (`#rrggbb`; the POS picks dark or light text from it automatically) and a *picture*. Pictures are PNG/JPEG/WebP up to 4 MB, centre-cropped to 4:3 and shrunk to 400x300 on upload, so every button has the same picture area and the name and price always have their own strip underneath. A picture is stored once by hash (`menu_images`) and the package carries each picture once (`menu_image` rows).
- **Catalog > Quick menus**: the tabs at the side of the order screen. Name = tab label, choose the items, set the tab order. Can be limited to sites. Once any quick menu is defined here the POS shows only these.
- **Catalog > POS look and feel** (`theme`): style (MensaOS classic, Night, High contrast, Warm café, Forest), main/accent/background/panel/text colours, button corners, text size, item button size, picture or colour-only item buttons, lettering. One active theme per site; a site's own theme beats the one for every site. Text that would be unreadable on its background (contrast below 3:1) is refused.
- Untested here: run `php artisan migrate` and `php artisan test` (new: `tests/Feature/MenuLookTest.php`). Needs the PHP GD extension for resizing pictures.
- Limits: each picture adds roughly 15-40 KB to every site's package. A theme changes colours and sizes only; it cannot move buttons or add screens.

## Desktop POS activation (Phase 1)
Sites → **Activation code** makes a one-time code (60 minutes, stored hashed; a newer code withdraws the older one). The desktop POS exchanges it at `POST /api/v1/activate` (throttled 10/min) for a fresh site token, registers the terminal and audits it. Activating again (a replaced main till) issues a new token, so the old till stops syncing. Test: `ActivationTest` (never run).

## Backup till takeover (Phase 1)
`sites.primary_epoch` (default 1). Each sync request carries `X-Primary-Epoch`; a higher value (a promoted backup till) takes the site over and is audited as `site.primary_changed`; a lower value, or no header after a takeover, is refused with `409 STALE_PRIMARY`. Test: `ActivationTest::test_a_promoted_backup_takes_the_site_over...` (never run).

## Phone apps: user tokens and the stock-count app (Phase 3)
- `POST /api/v1/app/auth/login` (email, password, `app` = `stock` or `owner`, `device_name`) returns a bearer token `ut_…`. Only a hash is stored. Tokens are scoped to one app, last `backoffice.app_token_days` (30 by default), and stop working when the user is disabled or loses the permission (`stock.adjust` for stock, `sales.view` for owner). Logins are throttled and use the same lockout as the web sign-in.
- `user.token:stock` guards `/api/v1/app/stock/*`: list sites you may count, start a count, read it, save lines, submit.
- Counts are **blind**: while a count is open the phone never receives expected quantities or variances; they appear only after submit. Saving a line sets its quantity (safe to repeat), so the phone can resend after a dead zone.
- Submitting does not change stock. A manager approves the count in the Back Office as before.
- The app lives at `/app/stock/` (installable PWA, HTTPS required). Counts are written to the phone first and sent in the background. Camera scanning needs `BarcodeDetector` (Chrome on Android); otherwise type the code or use a Bluetooth/USB scanner that types into the search box.
- Browser test: `NODE_PATH=$(npm root -g) node tests/browser/stock.test.cjs` (mock Back Office, real Chromium).

## Owner app and Back Office alerts (Phase 3)
- App at `/app/owner/` (installable PWA, HTTPS required). Sign in with your Back Office email and password; needs `sales.view`. Token scope `owner` (`user.token:owner`).
- `GET /api/v1/app/owner/summary`: today's sales per site you may see, a 7-day series in the main currency (sales in other currencies are counted separately, never added), whether each site's till has been heard from in the last 15 minutes, low-stock items (with `purchasing.view`), pending approvals and unread alerts.
- Approvals inbox: submitted **stock counts** (`stock.adjust`) and **purchase orders** (`purchasing.approve`) for sites you may see. Decisions go through the same services as the website, so the same rules apply: reasons are required to send back, and with `require_second_approver` on, nobody approves their own work (the app shows "needs someone else"). Approving a count posts its differences to stock.
- Alerts: submitting a count or a purchase order stores a notification for every user who can decide it (except the submitter) and sends Web Push to their subscribed phones. Push is library-free (RFC 8291 + VAPID, checked against the RFC test vector in `tests/Unit/WebPushTest.php`). VAPID keys are created on first use and kept in `settings`. Set `BO_PUSH_SUBJECT` to a `mailto:` address push services can reach. A failed push never blocks the action; the alert is still waiting in the app. iPhone needs the app added to the Home Screen.
- The inbox also holds **leave requests** (`leave.approve`, only employees you may see; nobody decides their own leave) and **expense claims** (`finance.approve`; with `require_second_approver` on, not your own). Submitting either alerts the people who can decide it.
- **Quiet till alert**: `php artisan alerts:till-quiet` (scheduled every 5 minutes) tells users with `ops.view` for that site when its till has not reported for `BO_ALERT_TILL_QUIET_MINUTES` (20). One alert per outage; sites silent for over a day are treated as switched off and skipped.
- Not in this slice: configurable alert rules (large voids, cash differences), reports beyond today/7 days, paying expenses from the phone.
- Browser test: `NODE_PATH=$(npm root -g) node tests/browser/owner.test.cjs`.

## Licence from the MensaOS Admin portal (Phase 2)
Off by default (`BO_LICENSE_REQUIRED=false`), so a self-hosted install is unaffected. To switch it on, set in `.env`:
`BO_LICENSE_REQUIRED=true`, `BO_LICENSE_PUBLIC_KEY` (from the portal's `php artisan license:keys`), `BO_ADMIN_URL`, `ADMIN_DEPLOYMENT_TOKEN` (shown once when the portal makes this deployment's token).
- `php artisan license:refresh` (scheduled hourly when required) fetches the licence, checks its signature with the public key, and stores it. Offline is fine; the stored licence keeps working. A licence that does not verify is never stored.
- The check itself is offline (`App\Support\LicenseVerifier`, same file as the portal's). States: valid, grace (warning banner, nothing blocked), expired / invalid / revoked / missing.
- When expired, invalid, revoked or missing: **new sites and publishing configuration are blocked** (402 `LICENSE`); sales, sync, reports and approvals carry on. While valid or in grace, the plan's site limit still applies. A new install has `BO_LICENSE_SETUP_DAYS` (14) before a first licence must arrive.
- The portal answering `SUSPENDED` or `NO_LICENSE` marks the licence revoked until a good one arrives.
- Not enforced yet: the terminal (till) limit, feature flags from the licence, and any check inside the POS itself.

## Version check and updates (Phase 2)
With the licence switched on (`BO_LICENSE_REQUIRED=true`), `php artisan update:check` (hourly) asks the portal whether this version is current and sends `X-App-Version` (`backoffice.ops.version` / `APP_RELEASE`). **MensaOS applies updates itself** (backup, new files, migration, worker restart, smoke test), staged across customers; this installation only learns the state: `current`, `update_available`, `update_due` (a banner with the date) or `update_required`. When a version is out of support (`update_required`), new sites and publishing configuration are blocked, as with an expired licence; sales, sync and reports carry on. Set `APP_RELEASE` in `.env` to the version you run, so the portal knows it.

## Reporting health to MensaOS

When the licence is required (`BO_LICENSE_REQUIRED`), `php artisan health:report` runs hourly and sends the MensaOS Admin portal a summary: the health check statuses, how many sites and tills there are, how many tills are quiet, the version, and the licence and update state. `php artisan health:report --show` prints what would be sent. If the portal cannot be reached it simply tries again next hour.

## MensaOS support access

MensaOS support can open this Back Office, read-only, only through a link made by the portal for this installation, for a stated reason and a limited time (never more than 2 hours). The link works once. While access is open a banner shows who, why and until when, and an owner can end it with **End access now**. Support can look at sites, operations, integrations, configuration and the audit log; it cannot change anything, and it cannot see sales, customers, staff or money. Entering, every page viewed and ending are in **Audit log** (`support.*`). The support user does not appear in the user list and cannot be edited or created by hand.

## Customer loyalty app (members)

A phone app for the business's own customers, at `/app/member/` on the business's subdomain (HTTPS needed to install it). Loyalty is valid in this one business only: there is one customer list and one points balance here.

Switch it on with `BO_MEMBER_APP=true` (off by default). `BO_MEMBER_SIGNUP=false` stops new people joining from the app (existing customers can still sign in). `BO_MEMBER_TOKEN_DAYS` (default 90) is how long a phone stays signed in. Email must work (the usual Laravel mail settings), because sign-in is a 6-digit code sent by email: valid 10 minutes, once, 5 tries, at most 3 codes per address per 15 minutes. Codes are stored only as keyed hashes. Asking for a code looks the same whether or not the address is known.

What a member can do: sign in or join (a new person gets a customer record, source "web", and a loyalty account; the marketing checkbox is recorded as a consent answer, default no); see points, what they are worth, tier and the way to the next tier; show a Code 128 barcode of their member number (the till's loyalty lookup already accepts it); see their history (staff reasons are never shown); see vouchers made out to them that can still be used; change their name and email-marketing consent; ask for a copy of their data or for deletion. Those two requests land in **Customers → requests** for staff to handle; nothing is exported or erased automatically. A suspended member can still look; a closed one cannot sign in. Merged customers sign in as the survivor; erased ones cannot.

API: `POST /api/v1/app/member/auth/code`, `auth/verify`, then with `Bearer mt_…`: `GET me`, `PATCH me`, `GET history`, `GET vouchers`, `POST requests`, `POST auth/logout`. A member token cannot be used on any staff API, and the reverse.

Not yet: sign-in by SMS or WhatsApp (email only), points that are about to expire, redeeming points from the phone (redeeming stays at the till), push notifications to members.

## M-Pesa
Open M-Pesa in the menu: enter shortcode and Daraja keys, press Register to register the C2B URLs with Safaricom. STK callbacks are relayed automatically to tills linked to this Back Office. All transactions are listed and exportable to CSV.

## M-Pesa QR
In M-Pesa settings tick "Show an M-Pesa QR on the till", enter the merchant name (shown to the guest, max 26 characters) and choose Till number (buy goods) or Paybill. The Back Office then makes Safaricom dynamic QR codes for the tills (`POST /api/v1/mpesa/qr`); payments arrive through the registered C2B addresses.

## Default Admin, POS connect and sync status
- Every deployment gets a default **Admin** user (password `Mentoruser@47`, created after migrations or by `php artisan mentor:ensure-admin`). It is public knowledge: change the password at first sign-in. It signs in to the Back Office (username or email) and to the POS with the same credentials.
- Users have an access choice: Back Office, POS, or both. POS access needs a unique 4–8 digit PIN; Admin-style accounts may also use username and password on the till.
- `POST /api/v1/connect` (username, password, optional site_code and terminal) lets the POS first-run setup link a till without a code. It creates the Main site when there is none.
- **Sync status** (sidebar) shows each till's last sync in and out, queue, address and last error. **Force sync** is delivered on the till's next heartbeat (`force_sync: true`).

## Tree views and item creation checks
- Stock groups and POS menu categories nest (parent and child, up to 6 levels for groups). Stock items (Products), the quick item list, Stock on hand, menu Categories and menu Items are shown as collapsible trees: item counts roll up each branch, Stock on hand also rolls up value and low-stock counts. Search keeps the matching rows and their parent groups open. Stock items also has a Flat list switch.
- "+ Subgroup" / "+ Subcategory" start a child of that group; menu items appear under every category they belong to.
- New stock items: a blank code is generated (ITM-00001...), "Make a quick code" takes the next free number (also the scale-barcode PLU), and a second item with the same name saves but shows a warning.

## Food cost, consumption analysis and cost methods
Stock reports now has three more reports, and the **Cost method** choice on the Stock reports page (moving weighted average, FIFO or LIFO) sets which method they start on:
- **Cost method comparison:** per item, the cost of what was used in the period and the value of what is left under each method.
- **Food cost:** per menu item sold, sales, recipe cost, food cost % and margin on the chosen method.
- **Consumption analysis:** per stock item, what recipes say sales used against what counts found missing, in quantity and money, with waste and production use alongside.
The books always carry the moving weighted average. FIFO and LIFO are worked out from the stock movements, per storage, and show what the same movements would have cost; they do not change booked values. Revaluations (landed costs) move only the average. A transfer arrives in the other storage at the cost it left at.

## Staff certificates, tests and leave

- **Certificates & tests** (People menu): tracks health certificates and staff tests from the date of issue to the date of expiry. What is tracked, its usual validity and whether everyone must hold it are set on that page (starting points only: set them to your local public-health rules). The newest record per person and kind is the one that counts. States: valid, expiring, expired, failed, pending, missing.
- **Notices:** `php artisan hr:compliance-notify` runs daily at 07:30 (needs the scheduler: `* * * * * php artisan schedule:run`). It warns 30, 14 and 7 days before expiry and once when expired: in the app to people with `hr.documents` who can see the employee, and by email to the employee (`backoffice.hr.compliance_email_employee`). Each notice is sent once per record, threshold, channel and recipient.
- **Leave:** each request has its own page with a progress trail, balance after approval, same-department clashes, a cover person and an optional supporting document. A line manager can recommend a request; set `backoffice.hr.leave_require_recommendation` to make that a rule before approval. The requester and the employee are told of the decision. A month calendar sits beside the list.
- **Look:** `public/css/bo-ui.css` restyles the whole Back Office; it changes no behaviour.

## Reservation desk

Banqueting > Reservations now opens as a desk with four views: the list (day numbers, range and status chips, search, and a right-hand **New entry** drawer with party-size chips and a **Walk-in** type that books for now and seats the guest at once), a venue **Timeline** for any day (table bookings and banquets by the site's clock), **Analytics** (bookings, returning guests, cancellation and no-show rates, average party, per-day and per-source charts) and **Activity** (who changed what). 

### Floor plan and waitlist

- **Floor plan** (Banqueting > Floor plan): each venue has tables with a name, seats and shape. *Edit* mode (needs `bookings.setup`) lets you drag tables to match the room; *Live* mode shows each table free, reserved or occupied at any date and time, and clicking an empty table opens the New entry drawer with it filled in. A reservation can be given a table from the drawer, its own page, or when seating. One table cannot hold two live reservations whose stays overlap, and a party bigger than the seats needs "push tables together". Changing a booking's time or venue re-checks this.
- **Waitlist**: add a party (also from the drawer's Waitlist type), mark *Table ready*, then *Seat* (books for now, assigns a table and seats it through the normal rules) or *Left*. Telling the guest is a tap on WhatsApp or Call from that screen; nothing is sent automatically.

## Events: entrance ticketing

Open an event and choose **Tickets & entrance**. Turn ticketing on, add ticket types (price, capacity, tickets per order, an optional sales window in the site's time), then sell at the counter: pick quantities, take cash, M-Pesa, card or bank (a reference is required for all but cash), choose the account the money goes into, and print the tickets. Each ticket has a QR code and a 10-character code (no 0/O/1/I/L). Free ticket types take no money. A repeat submit of the same sale returns the first order.

**Gate** (Open the gate): scan with a handheld scanner (it types into the box), the phone camera (browsers that support the BarcodeDetector API, mainly Chrome on Android) or type the code. A code admits once; a second scan says when it was used. Tickets are accepted from six hours before the event until six hours after, or any time with "Allow outside event hours". Undo is on the "Just admitted" list.

**Money:** each sale is one account entry of type `ticket_sale`, posted to revenue "Banqueting and events" when the ledger runs (income is recognised when sold; VAT is not split out, so check this with your accountant). A **refund** (needs `bookings.finance`) voids the order's tickets and reverses the entry, but only while none has been used.

Not built: online ticket checkout for the public, and per-ticket refunds (refunds are by order).

## Online tickets (M-Pesa and card)
1. **M-Pesa**: in M-Pesa settings also save the *Lipa na M-Pesa passkey* (from the Daraja app). Online buyers get an STK push to their phone; the result comes to the same STK address the tills use. "QR pays a" decides till number (buy goods) or paybill for the push.
2. **Card**: open *Card payments* in the menu, save the Pesapal consumer key and secret, choose sandbox or live, tick "Accept card payments", save, then press *Register with Pesapal* (this registers the notification address and keeps its id). Changing keys or environment needs a new registration. Buyers pay on Pesapal's own page; card details never reach this system.
3. **Per event**: open the event's *Tickets & entrance* page, add ticket types, then in *Sell online* choose the account online money is recorded in (for card money, a "Pesapal clearing" account is sensible) and turn the page on. The buyer page is `/tickets/{SITE CODE}/{event id}`.
4. **How an order runs**: it starts unpaid and holds its tickets (10 minutes for M-Pesa, 30 for card; a minute-by-minute job releases lapsed holds). When the money is confirmed the tickets become valid, one `ticket_sale` entry is posted to the online account and the buyer is emailed a link to their QR tickets. Pesapal's notification is only a nudge: the result is read back from Pesapal before anything is marked paid. If the STK callback is lost, the order page asks Safaricom after 25 seconds.
5. **Late payments**: if the money arrives after the hold lapsed, the tickets are restored when there is room; otherwise the order shows "paid late: refund" and is refunded from the orders list. Refunding here reverses the books only: send the buyer's money back through M-Pesa or the Pesapal dashboard.

## Till Shift Manager (Sales > Till shifts)
- Needs `shifts.view` to see and `shifts.verify` to reconcile and accept (managers and accountants have both).
- Colours: ongoing **blue**; closed with no difference, waiting **black**; closed short **red**; closed over **yellow**; accepted **green**.
- Opening a shift gives its report: **X** while ongoing, **Z** once closed: receipts (number, total, tax, discount), payment modes, cash drawer, every closing count entry and the result. Click a receipt for its lines, subtotal, discount, tax and total. Complimentary receipts show their value but tally as 0.00; staff bills show who will pay.
- To accept a closed shift: (1) for every way of paying other than cash, press *Matches* if the bank/M-Pesa shows the same amount, or *Does not match*, enter what was received and either add the shortfall to a staff member's account or write it off with a reason; (2) verify the cash (exact: verify; short: confirm the charge to staff or write it off; over: verify with a note); (3) press *Accept shift*.
- Write-offs post Dr **6150 Till differences written off** (an expense account in the chart, created by the migration) and staff charges post Dr **1520 Staff owing the business**, both against the clearing account the money should have reached (mobile, card, cash or other). Staff charges are listed in `staff_charges`; recovering them through payroll is not built yet.
- Decisions cannot be undone from this screen: correct a mistake with a reversing journal.

## Standard chart, shift posting, undo and staff charges

- **Standard Kenyan chart.** `app/Support/ChartDefaults.php` holds about 110 accounts (cash and bank, stock by store, receivables, fixed assets, payables and taxes, equity, sales by food/beverage/bar, cost of sales, staff costs, operating expenses, finance costs, depreciation, income tax). New installs get them; `2027_12_11_000001_standard_chart.php` adds any that are missing to an existing book without touching what is there. Every account can be renamed, renumbered and rearranged; each keeps its system key. `ChartService::byKey` makes a missing standard account on demand, so a posting never fails for want of one. The profit and loss now also shows other income, depreciation, finance costs and income tax when they have figures.
- **Till acceptance posts the sales.** Accepting a shift posts one balanced entry (`ShiftPostingService`): tenders to cash, M-Pesa, card or other clearing; staff bills to *Staff owing the business* (and a staff charge payroll can take); complimentary receipts to *Complimentary items*; discounts, service charge income, output VAT and sales by category (food, bar, beverage, other). A cash surplus is held in *Money to be accounted for*. The daily ledger sync leaves the sales of any till shift to this step; sales with no till shift still post by day.
- **Undo.** On the shift screen: *Undo* beside a verified mode or the cash (reverses its entry, cancels the staff charge, lets it be decided again), and *Reopen this shift* (reverses the sales entry, back to waiting). A cash write-off the till already applied is put back on the cashier's account through the heartbeat (`till_reinstates`).
- **Staff charges in payroll.** *Payroll > Staff charges* lists what staff owe. In a draft or calculated run, deduct all or part of a charge; it appears on the payslip as a deduction, is recovered when the run is approved (Dr other deductions, Cr Staff owing the business), is restored if the run is voided, and the deduction can be undone before approval. A charge can be waived (written off).
- **Department codes.** Each department has a code of 1 to 4 digits (made for you from 1001, or typed). Employee numbers are `code-n` (1001-1, 42-2). The till's staff number finds the employee for a shift.

## Cost and revenue storages, requisitions, returns and stock reconciliation

- **Purpose.** Each storage is a *cost centre* (purchases and transfers, nothing sold) or a *revenue centre* (sells). The default storage must be a cost centre. Purpose cannot change while the storage holds stock. A revenue storage lists the menu categories it sells (blank = the rest).
- **Movement rules.** Stock leaves a revenue storage only by sale, write-off (with a reason) or a return transfer. Stock goes into a revenue storage only against an approved **storage requisition** (Stock > Storage requisition: requested, approved, possibly for less, then issued), or by someone with `stock.issue_direct`.
- **Return transfer.** *Send back* on a posted storage transfer returns up to what it sent and has not already returned, at cost, to the storage it came from (or another cost storage).
- **Sales take stock out.** Accepting a till shift takes what its sales used (menu recipe at the sale's date, times quantity) out of the revenue storage chosen by the sale's category, at cost, and posts it to cost of sales. Reopening the shift puts it back. A revenue storage may go below zero; the count shows it. Sales with no recipe, or no revenue storage to take them, take nothing.
- **Custody and handovers (Stock > Custody and handovers).** Each storage has an open custody period with named custodians. A handover counts the storage, the incoming custodians verify, and signing the handover closes the period and opens the next. A shortage belongs to those who held the storage in the period, shared by hours held.
- **Tolerance rules (Stock > Tolerance rules).** A rule (per storage or per site) allows a % of usage, a % of purchases or a fixed amount per month, cumulative through the month. Loss within it is booked as allowed loss (Dr Allowed stock loss / Cr Stock count differences) when the count is approved. Loss over it is amber up to the rule's multiple, then red. Staff must be recorded as told the rule before a charge-back to them.
- **Stock reconciliation and variance cases.** Counts are blind. A shortage is valued at cost and becomes a case. The excess over tolerance must be decided before the count can be approved when the storage has custodians or a rule. Five dispositions: belongs to another account, write off, charge back to staff, supplier claim, insurance claim. Charge-backs go proposed, approved, acknowledged, then released after a dispute window (setting `chargeback_dispute_days`, default 3). A monthly cap per person is the setting `chargeback_cap_cents` (0 = none). Release posts Dr Staff owing the business / Cr Stock count differences and Cr Staff penalties and creates a staff charge for payroll. Nothing is taken from pay automatically. Deductions from wages are limited by employment law, so confirm the limits with your lawyer. Cancelling reverses the journal and voids the charge unless payroll has begun taking it. The old setting `stock_tolerance_pct` is no longer used.
- Not built yet: the "deducts from" storage for food (restaurant sales taking ingredients from the commissary), "Issue to production" naming, storage locations, par levels and prep plans.

## Consumption policy (Stock > Consumption policy)

By default, stock issued to a storage stays in stock there. A policy per storage (and optionally per stock group) can say it is **expensed when issued**: the issue takes the stock out of the source at its cost, holds nothing at the destination, and charges the cost to the expense account chosen. The posting uses the account stored on the ledger row, so reports and the trial balance follow it. Voiding the issue puts the stock back and reverses the charge. The group policy beats the storage's general one. Returns are never expensed. Needs the permission `stock.policy` (managers have it).

## Batches, expiry and temperature (Stock > Batches and expiry)

An item can be kept in batches (item form: Keep in batches with expiry dates) and can have a warmest delivery temperature. When goods are received, the delivery form asks for batch number and expiry (the expiry defaults from the item's storage life) and, for items with a temperature limit, the temperature. An expired delivery is refused. A delivery warmer than the limit is refused unless a reason is written; if accepted, its batch is **held** (quarantined) until someone releases it. Stock leaving a storage for any reason (sale, transfer, waste, count shortage, production) takes from the batch that expires first, and from held batches only when nothing else is left. Transfers carry the batch and expiry dates to the receiving storage, and a void brings them back. Stock added without batch details (a count surplus, an adjustment) goes into a batch called UNBATCHED with no expiry, which goes out last. Turning batches on for an item that already has stock turns that stock into one UNBATCHED batch per storage. The Batches page lists what is expiring (setting `expiry_warning_days`, default 7), expired, or held, and lets you hold, release or write off a batch with a reason. Permission `stock.batch` (managers and storekeepers); writing off also needs `stock.adjust`. Batches follow the stock ledger row by row, so they always add up to the balance.

## Stock comes out when each sale syncs; charge-back settlement

- **Sale depletion.** Each closed sale takes its recipe stock out of the revenue storage as soon as it syncs from the till, not when the shift is accepted. A re-sent sale posts only the difference, a voided sale puts the stock back at the cost it left at, and a stock problem never loses the sale. The storage a sale deducts from is chosen by the sale's till (storage field "Deducts for these tills"), then its category ("Sells these categories"), then the one revenue storage with no list. Cost of sales is posted from the stock movements, so the books are unchanged except that stock and cost of sales are now current rather than waiting for acceptance. Shifts accepted under the old way (stock taken at acceptance) are left alone so nothing is taken twice. Refunds are money only; return stock to a storage with a return transfer or write it off.
- **Charge-backs and payroll.** A charge-back goes proposed, approved, acknowledged by the person, then (after the dispute window) released, and only then does payroll see it as a staff charge. A charge-back can instead be **paid by the person** (cash, M-Pesa or bank, with a receipt or code) once it is approved and acknowledged. Paying is the person accepting it, so the window need not run out, and no staff charge is created. A released staff charge can also be paid directly, in part or whole, from Payroll > Staff charges ("Staff paid"), and a mistaken payment can be undone. All of these post against Staff owing the business and the cash, M-Pesa or bank account.

## Apportionment (Stock > Production and Write-off > Apportionment)

A **cutting plan** names the item that is cut, how the cost is shared (by weight, by market value, or by shares) and what each unit is expected to give: main results, by-products and waste. A **run** cuts a quantity of that item, takes it from one storage (the kitchen) and puts the results into another (the commissary), so this is also the issue to production. Both storages must be cost storages. You enter what actually came out. Main results and by-products carry cost (the last one takes the rounding remainder, so they add up to the whole input cost exactly), and waste carries none. Results and waste may not weigh more than what went in (when all are in the same unit). Each run records its yield (good output as a percentage of input) and shows each result against what the plan expected. A run can be voided like any production document and everything goes back to both storages. Cooking and one-off cuts without a plan are still on the Production page. "Make a batch from its recipe" can now also take its ingredients from a different storage than the one that receives the product.

## Stock control dashboard (Stock > Stock control dashboard)

One page of what needs attention, each tile leading to where it is dealt with: expired, expiring and held batches; counts waiting for a decision and handovers being counted; storages with nobody in charge; charge-backs in progress by stage; items at or below reorder level and balances below zero; waste this month and the average cutting yield over the last 30 days. Below the tiles: the **86 list** (menu items with a recipe whose ingredient is not in stock in any revenue storage of the site, with what they are out of) and tolerance used this month for each storage that has a rule. Computed live from the ledger and documents, for the sites the user can see.

**Sidebar, Quick reports and charts.** The sidebar is grouped into Sales Management, Purchase Manager, Inventory, Finance, HR, CRM, Banqueting and Administration; sections are collapsed and opening one closes the others. Sales report types (By tender, By order type, By shift/waiter/item/category) are tabs at the top of Quick reports, and grid cards no longer overlap. Charts (`public/js/bo-charts.js`, SVG, no library, works offline) are on Quick reports, report types, Purchasing, Inventory dashboard, Finance accounts, P&L, HR, Payroll, CRM customers and Banqueting analytics.

**Full demo data.** `php artisan demo:seed` (or `db:seed --class=DemoDataSeeder`) loads historical demo data for every module: two sites (Westlands WL, Karen KR) with terminals and storages; 60 days of sales through the Ingestor (tenders, order types, servers, shifts, voids, refunds, tips); inventory (groups, 19 items, balances, waste); purchasing (6 suppliers, weekly POs in every status, goods receipts, supplier invoices); HR (12 employees, departments, pay profiles, 3 paid payroll runs, attendance); finance (5 accounts with entries, expense categories and expenses); CRM (customers and companies); banqueting (venues and 10 events). Runs once (marker setting). Demo figures only; payroll deductions are simplified. Trading demo rows can be removed with `php artisan demo:clear`. The newer modules are seeded by a separate step guarded by its own marker (`demo_extras_seeded`), so `php artisan demo:seed` on an install that was already seeded still adds them once: four demo staff users, the Kitchen supervisor and Shift manager designations (the latter with a time condition and a deny), extra designations with dates and sites, a timed personal permission and a critical one waiting for a second person, a closed and an open access review, security policies, three delivery zones, delivery rules, seven delivery reasons, five shelf-life dishes (codes match the demo menu SKUs) and storage control rules.

## MensaOS rebrand
Product name is now **MensaOS** (POS, Back Office, Admin). Palette: Navy `#072D59` surfaces, Seal Blue `#DBF2FC` text/structure, Crimson Pink `#FD6E88` the single primary action per screen, Ground `#070D22`. Space Grotesk for headlines, Inter for body. Logos, icons and favicons are in `public/brand/` (from the brand kit). Identifiers were left alone on purpose (command names such as `mentor:ensure-admin`, `mentorQR`, the `mentor.local` default emails, the default Admin password), so existing installs, scripts and sync keep working.

**Module dashboards.** Each module opens with "Dashboard & analytics" at the top of its sidebar section: Sales, Purchase Manager, Finance, HR and CRM have a new dashboard (`/dashboards/{module}`: tiles, four charts, links to the module's reports); Inventory and Banqueting link to their existing ones.

## Cash locations, petty cash vouchers and standing payments (Finances)
- **Cash locations** are financial accounts of kind cash, petty cash, safe, till float, mobile money wallet or bank (Finances > Cash Balance). A location can have a **float** (the level it is topped back up to) and a **custodian**. **Finances > Cash Position** shows balances, bills due in 30 days, approved vouchers not yet paid, and money moved in the last 30 days. The POS cash register stays counted at each till shift.
- **Withdrawals used for small expenses:** top up the box with a transfer from the bank (Petty Cash Vouchers > Top up; empty amount = back to the float), then pay out against **petty cash vouchers**: asked for, approved by someone else (never the requester), paid out by the custodian, receipt number kept. A paid voucher is one ledger entry charged to its expense category; a wrong one is voided with a reversal. Drafts can be edited and deleted; nothing paid can be deleted.
- **Standing payments** (Finances > Standing Payments): rent, internet, water, electricity, insurance, permits. Each has payee, category, site, usual amount (or "metered"), frequency (monthly, quarterly, every 6 months, yearly), due day (a short month uses its last day), how many days ahead the bill is made, method (cash, cheque, bank transfer, mobile money, standing order) and the usual account.
- **Automatic bills:** `php artisan bills:generate` runs daily at 05:00 (needs the scheduler) and also when a standing payment is saved or "Make due bills now" is pressed. One bill per period, never duplicated. Metered bills get their real amount before payment.
- **Posting a payment** (Finances > Payment Schedule > open a bill): choose method, account and reference (cheque number, bank reference, M-Pesa code). Cheques, transfers and standing orders must come from a bank account, cash from a cash location, mobile money from a wallet or bank. One ledger entry is made; "Undo payment" reverses it. A bill can be skipped with a reason (it stays on record).
- Lists have date and range filters; draft vouchers can be edited and deleted from the list.


## Phone apps

Administration > Phone apps lists the addresses of the Stock count (`/app/stock/`), Owner (`/app/owner/`) and Member (`/app/member/`) apps with Open and Copy buttons. Open one on the phone, sign in, then install it from the browser menu (HTTPS required).

Every visible entity in `config/entities.php` (including Floor & table numbering) gets its `config/{entity}` pages automatically.

## Staff, Owner and Stock apps (v2)

All three apps use the MensaOS brand kit (Ground and Navy surfaces, Seal Blue text, Crimson Pink for the one main action, Space Grotesk and Inter). The shared source is `public/app/_shared/brand.css` and `ui.js`; each app folder holds a copy, so after changing the source run `for a in staff owner stock; do cp public/app/_shared/{brand.css,ui.js} public/app/$a/; done`.

- **Staff** (`/app/staff/`): sign in with a Back Office login that HR has linked to the employee record (Employee form, "Back-office login"). Give the login the role `staff` (no Back Office permissions). Shows the HR profile, published schedule, leave balances and requests (the request follows the normal approval flow; a waiting request can be withdrawn), own performance, and leaderboards. A department is judged on what its work produces: names containing service/waiter/bar/floor are ranked on sales (sales are matched to the employee's display name, as the POS prints it), kitchen/production/chef on production output, store/stock on counts done, everything else on hours worked. Everyone also has a time-keeping board (clocked in within 10 minutes of the rostered start).
- **Owner** (`/app/owner/`): Overview (sales, hours, sites, top sellers, categories, payment mix), Money (cash and bank, expenses by category and source, bills to pay, petty cash), Costs (food cost against target, wastage valued from the stock ledger, reorder list, today's stock takes), People (labour hours, on time, overtime, sales per labour hour, top sellers, kitchen output) and Inbox (approvals and alerts). Each tab respects the user's sites and permissions.
- **Stock** (`/app/stock/`): counts are started only against a shift of the Stock take plan.

### Stock take plan (Back Office > Inventory > Stock take plan)

Stock taking is configured first. For each site, add shifts (name, start and end time, days, which storage or the whole site), the number of counts required in each shift, and the people responsible. Run `php artisan migrate`. The stock app then lets only a responsible person start a count, only during the shift (plus 30 minutes), and only up to the number planned; with nothing planned it says so and starts nothing. Today's progress (done, running, missed) shows beside each shift and in the owner app. Shifts that have counts against them cannot be deleted, only switched off.


## Tasks and checklists (HR guide 7A)

HR, Tasks and Task templates (permission `tasks.manage`, given to the manager and hr roles; the owner has everything).

- **Templates** say what is done at a site, on which days, by when (site time) and by whom: everyone on the published rota in a job title ("Each person") or one task the first person takes ("One shared task"). A checklist has steps, one per line.
- **Daily tasks** are made from the templates for whoever is on the *published* rota that day and not on leave. `php artisan tasks:generate` runs every 15 minutes from the scheduler (so keep `schedule:run` going), and opening the Tasks board also makes the day's tasks. Running it again never doubles a task. A template that finds nobody on the rota is reported on the board.
- **One-off tasks** are given on the Tasks page to a person or to a job title.
- **Staff app, Tasks tab:** my tasks and shared ones I may take, tick the steps, hand in with a note. Every step must be ticked before handing in. Ticking and handing in need a connection; the last list is kept for reading offline.
- **Checking:** a supervisor closes a task or sends it back with a reason (it returns to the person, counts as rework). Nobody checks their own work.
- **Overdue:** 15 minutes past due, managers of the site are told once (in-app and push). The Staff app Tasks tab and Home show the person's on-time rate and sent-back count.
- Not built yet: QR or NFC rounds and task dependencies. Run `php artisan migrate`.

### Photo evidence and inspections

- **Photos:** tick "Needs a photo as proof" on a template or a one-off task. In the Staff app the person taps Take photo (the phone camera opens; the photo is shrunk to 1280 px before sending), up to 6 per task, and can remove one until the task is handed in. A task that needs a photo cannot be handed in without one. Photos are stored privately (storage/app/private/task-photos), only the person and managers of that site can see them, and managers see thumbnails on the Tasks board.
- **Inspection forms** (HR, Inspection forms): a list of points, each marked pass, fail or not applicable; the score is passes out of passes plus fails; each form has a pass mark (default 80%).
- **Spot checks:** link a form to a task template with a "share checked" percentage. When someone hands the task in it is picked at random at that rate. A picked task cannot be closed until a passing inspection has been recorded for that hand-in; a failed inspection sends it back automatically with the score as the reason. Managers can also inspect anything at any time (Inspections, New inspection), for a person or an area.
- **Fairness:** nobody inspects their own work, and a person's average is only shown (Inspections page and Staff app) after 3 scored inspections in the period.
- GD is needed for the photo tests (`UploadedFile::fake()->image`). Run `php artisan migrate`.


## Certificates that block the rota, and SOPs (HR guide 5 and 7B)

**Certificates and the rota.** Certificates and tests were already tracked (HR, Certificates & tests: kinds, expiry dates, warnings at 30, 14 and 7 days). New: the **Rota rules** card on that page, per certificate type:
- *Blocks the rota*: when ticked, a person cannot be put on a shift (saved or published) if the certificate their role needs is missing, failed or lapsed.
- *Grace (days)*: after expiry the shift is still allowed, with a warning that names the date the grace ends; after that it is blocked. 0 means blocked from the day after expiry.
- *Job titles that must hold it*: on top of "required for everyone" (set on the type). The role is the shift's job title, or the person's own title when the shift has none, so a cook covering as a waiter is judged as a waiter.
- The **day worked** decides, not today: a certificate ending on the 5th blocks shifts from the 6th (or after its grace). A renewal record lifts the block. A pending test result warns; a failed one blocks.
- Publishing checks again, so a certificate that turns out to have ended stops the publish.
- The daily run (07:30) also tells managers once per record when a lapsed certificate (grace over) still has published shifts ahead ("Rota at risk").
- Nothing changes until a type is switched to block the rota. Rules need `hr.approve`. Run `php artisan migrate`.

**SOPs** (HR, Procedures (SOPs), permission `hr.manage`). Write a procedure as plain text (`# heading`, `1.` steps, `-` bullets), save drafts, and publish. Each publish is a new version; the old one is archived and kept. "Staff must read and acknowledge it" with job titles and sites (blank means everyone) makes it required; otherwise it is an open library entry. A new published version has to be acknowledged again, people who must read it are notified, and the page lists who is outstanding. An optional review interval sets a review date. Staff read and acknowledge in the Staff app (Procedures card on Home); the last copy opened is kept for offline reading. Not built: images or video in a procedure, quizzes after reading, training courses with classroom sessions.

## Events calendar redesign (Banqueting > Calendar)
- New layout: a mini month calendar (dots on busy days), a **Reminder** card for the next event, filters (site, table reservations on/off, event type, status, venue) and a **Daily / Weekly / Monthly** switch with **+ Create Event**.
- Day and week views are an hourly time grid with colour-coded cards by event type (dashed cards are table reservations), side-by-side lanes for overlaps, a "now" line, and guest count on each card. Month view shows chips with "+N more". Everything is in each site's own time zone and scoped to the user's sites.
- Filters are plain GET parameters (`view`, `date`, `site_id`, `kind[]`, `status[]`, `venue[]`, `res`, with `f=1` marking a submitted form), so any view can be bookmarked.
- Code: `BookingService::schedule()` (range query), `BookingController::calendar()`, `resources/views/banqueting/calendar.blade.php`.
- Demo data: `DemoDataSeeder::banquetingWeek()` adds 28 events around the current week and the weeks either side (all kinds and statuses, two venues, two sites) and table reservations for lunch and dinner over ten days. Run `php artisan migrate:fresh --seed` to load it.

## People screens redesign
Tasks, Time attendance, Timesheets, Leave calendar and Rota share `public/css/bo-hr.css` and the `partials/avatar` initials badge.
- **Tasks**: List (row cards with progress and status pill), Board (To do / In progress / Waiting for you / Checked) and Timeline (a lane per person, bars end at the due time, today marker). `?view=list|board|timeline`.
- **Time attendance**: stat strip (hours, late, still clocked in, missed punches, corrected, no rota shift) and a per-day bar showing the rota shift, late start, worked time and over time. Corrections sit under each record.
- **Timesheets**: totals strip and worked-versus-scheduled bars per person; the CSV is unchanged.
- **Leave calendar**: mini month, waiting-request card, leave-type filters (instant, no reload), Daily / Weekly / Monthly (`?view=day|week|month&d=YYYY-MM-DD`; `?m=YYYY-MM` still works).
- **Rota**: coloured shift cards by job title, striped drafts, "+" in any cell to add, click a shift to edit or remove it in a dialog, staffed-per-day row, stat strip.
Nothing about permissions, routes or saved data changed. Run `php artisan view:clear` after updating.

## Back Office look (tiles and interactive dashboards)
- `public/css/bo-tiles.css` styles every KPI tile (coloured edge, hover lift, arrow) and softens cards, tables and buttons app-wide. The sidebar's Overview item now highlights like the module sections (soft band with a pink edge) instead of a full-width slab.
- Overview: every tile links to the screen behind it; chips (All, Sales, Stock, Purchasing, Finance, Operations) show one section at a time; each chart has a line/bar switch and an enlarge button. Module dashboards use `.tile` tiles.
- No data, routes or permissions changed. Run `php artisan view:clear`.

## Recipe costing and menu engineering
**Cost reports** (Menu & Cost Analysis, same screen, CSV, saved reports and builder as the stock reports): recipe cost, ingredient cost, menu profitability, food cost %, beverage cost %, menu engineering matrix, menu contribution margin, ingredient price variance, weighted average costing, FIFO costing, theoretical consumption, actual consumption, portion variance, recipe cost changes (`MenuCostReportService`). Beverages are told from food by category name; set Setting `beverage_categories` (comma list) to choose exactly.

Menu: Inventory → Menu & Cost Analysis (Recipe costing, Menu engineering, Price Dynamics = cost alerts).
- **Recipes** keep their dated versions. Each ingredient line can now carry its own losses and a packaging flag: `FLOUR, 0.5, , prep=10, cook=5` and `BOX, 1, , pack`. Blank loss = the stock item's own preparation (cold) and cooking (heat) loss. Quantities are what is taken from stock; edible weight and edible yield are worked out from the losses. To know what to take for a net weight: net / ((1 − prep) × (1 − cook)).
- **Costing sheet** (`/costing/item/{sku}`): ingredients + packaging + a loading for labour and overhead = cost per portion; selling price from the price list (tax inside it removed); food cost %, contribution margin, margin %, the price that hits your target food cost, a what-if price, cost history chart. Settings per item (and size): portion weight, fixed packaging, overhead %, tax %, target food cost %.
- **Live recosting**: a delivery at a new cost, an approved or ended supplier price list, a recipe change, a finished production batch and a nightly check (04:00) re-cost every dish that uses the goods, through semi-finished recipes too. Every change is logged; a rise of 5% or more, or a rise on a dish already over its target, is an alert. Setting "Cost ingredients at" chooses the average stock cost or the cheapest agreed supplier price.
- **Menu engineering** (Kasavana and Smith): popular = share of units at least 70% of an even share; profitable = margin per unit at or above the menu's average (weighted by units). Classes: Star, Plowhorse, Puzzle, Dog, each with advice. Uses what each dish really sold for (revenue / units, tax out) and today's recipe cost. Needs closed sales and a complete recipe.

## Food production accounting
Menu: Inventory → Production and Write-off (Production orders, Work in progress, Batch costs). The older one-step "Cooking" screen stays for quick jobs.
- **Production order**: planned from a semi-finished item's recipe (quantity to make, source storage, target storage). The recipe cost per unit is kept as the standard.
- **Requisition**: ingredients are issued out of the source storage into the batch at the average cost of the day (all at once, part, or extras not in the recipe); unused ones can be returned at the cost they left at.
- **Work in progress**: while the order is open, what has been issued plus labour and overheads so far is its WIP value (Work in progress screen).
- **Labour** (person, minutes, hourly rate or the standing rate), **overheads** (manual lines plus standing rates: a % of materials and an amount per labour hour, added on completion) and **wastage** (an ingredient lost keeps its cost in the batch; the product lost reduces the good quantity).
- **Complete**: the good quantity goes into the target storage at the actual cost per unit = (materials + labour + overheads) / good units. Yield = good / expected, flagged below the tolerance. **Batch costs** compares actual with standard.
- **Transfer** finished goods to another storage or site at the batch's cost; **cancel** returns what is still held (losses stay as the cancelled batch's cost).
Nothing here posts to the general ledger yet. Run `php artisan migrate` (adds the costing and batch tables) and `php artisan view:clear`.

## Finance: ledger core, dimensions and finance reports
- **Dimensions** (Accounting → Dimensions): every journal line carries company, outlet, department (from HR), cost centre, revenue centre, project, business segment, sales channel, supplier, employee and product category, next to the branch. System postings tag company, the branch's outlet and (till-shift sales) the revenue centre automatically; manual journals choose them per line.
- **Journal states**: draft → submitted → approved → posted → reversed. Setting `require_second_approver` makes a second person approve; `separate_posting_step` makes approval and posting two steps. A posted or approved journal is locked at model level (editing or deleting throws); correct it with **Replace**, which reverses it and posts a linked replacement.
- **Finance reports** (Accounting → Finance Reports, `FinanceReportService`): 14 sales reports, 7 sales analytics (growth, average receipt, per cover/seat, weekday/weekend, channel profitability, discount dependency, leakage), 9 ledger reports (general ledger, account activity, journal register, audit trail, balance summary, suspense, unposted, period comparison, account reconciliation) and 6 ledger analytics (expenses by account and branch, revenue by account and department, balance movement, monthly trends, posting anomalies, unusual activity). Service periods come from Setting `service_periods` (e.g. `breakfast:5-11,lunch:11-16,dinner:16-23`).
- Run `php artisan migrate` (adds `dimensions` and the journal columns).

### Payables, procurement and receivables reports (`PayablesReportService`, on the Finance Reports page)
Accounts payable ageing, supplier balances, outstanding invoices, upcoming payments, supplier payment history, purchase price variance, invoice discrepancy (PO/goods-received matching findings), duplicate invoices, supplier spend, supplier performance; procurement analytics (spend by category, price inflation, payment trends, supplier concentration, early-payment discount opportunities, procurement savings); receivables (ageing, customer balances, credit limit review, collections, bad debt provision). Settings: `early_discount_pct`, `early_discount_days`, `supplier_concentration_pct`, `bad_debt_rates` (five percentages: not yet due, 1-30, 31-60, 61-90, over 90).

## Tax, eTIMS and month-end close

Run `php artisan migrate` (adds tax codes, eTIMS submissions, fixed assets, deferrals and close items), then `php artisan view:clear`.

- **Tax and eTIMS** (General Ledger menu): tax codes (VAT 16%, VAT 0%, exempt, withholding 5%/10%, corporate 30% are seeded and editable). Each supplier invoice is stamped on entry with its VAT (taken as included in the invoice total unless the supplier is VAT exempt) and the withholding from the supplier's withholding code. Suppliers now carry a tax PIN, a VAT-exempt flag and a withholding code.
- **eTIMS**: set the gateway address, your PIN, branch, item class code and communication key. Approved or paid invoices can be sent one by one; a refusal or network error is recorded and the invoice can be sent again. An accepted invoice is never sent twice. The field mapping follows KRA's purchase-save message and has not been run against a KRA sandbox. Check it before going live.
- **Tax reports** (Finance Reports, Tax and compliance): VAT return, tax reconciliation (sales and invoice tax against the VAT accounts in the ledger), withholding tax, exemptions, eTIMS status, corporate tax estimate.
- **Fixed assets and depreciation**: straight line from the month of purchase to the residual value; the run posts one journal per asset and month, once.
- **Accruals and prepayments**: prepayments spread evenly; accruals reverse the month after. Posted by the run on the Month-end Close page.
- **Month-end close checklist**: the system checks journals waiting, unposted items, suspense, inventory and bank reconciliation, depreciation, deferrals and unapproved invoices; people sign off accruals review, tax reconciliation, intercompany and statements. Turn on "Block closing until complete" to enforce it when closing a month on the Periods page.
- Supplier invoice ledger postings still do not split VAT (input VAT is reported from the invoice, not posted); book it by journal if you want it on the ledger.

## Budgets and forecasts

`php artisan migrate` adds budgets, budget lines and scenarios. Open General Ledger, Budgets and Forecasts.

- A budget is one year, by month and account, for one branch or the whole business, with optional department lines. Capital budgets use asset accounts. Amounts are in the account's natural direction (revenue earned, cost incurred, capital spent).
- Fill the grid by hand or "Fill from actuals" of an earlier year with an uplift %. Approval is by someone other than the author and locks the figures; revising makes the next version and needs a reason.
- **Against actual**: budget to date, actual (posted journals only), favourable/unfavourable variance and year used, per account and department.
- **Forecast** (operating budgets): months already over are actuals; the rest is projected at budget, at the last three months' average, or last year plus growth. Cash is opening cash plus each month's projected profit. It is a guide, not a cash-flow model (no receipt timing, stock or tax payments).
- **What-if**: change revenue, cost of sales, staff and other costs by a percentage for the months still to come, see the effect on the year's profit, and save the scenario.
- Limited-branch users see only budgets of their own branches.

## Customer invoices (receivables)

`php artisan migrate`, then `php artisan view:clear`. General Ledger, Customer Invoices.

- An invoice is written against a corporate (credit) account, with lines (description, quantity, price, tax %, revenue account; tax defaults to the standard VAT rate). Issuing it charges the account ledger, so balances, limits, statements and ageing already include it, and posts its own journal (Dr receivable, Cr revenue and VAT). The account-ledger sync skips these charges so nothing posts twice.
- **Credit approval**: an invoice that would take the account past its limit, or for an account on hold, waits for approval by someone other than its author.
- **Receipts**: "Receive payment" books the money into a bank or cash account and matches it to the oldest open invoices, to invoices you choose, or keeps it on account as a deposit/prepayment. Money on account is matched automatically to the next invoice issued, and can be matched or unmatched by hand.
- **Credit notes** (against an issued invoice, with tax, capped at the invoice total) post revenue and VAT back and lower the balance. A void reverses the charge and the journal, only while nothing is matched or credited.
- **Recurring invoices** (monthly, quarterly, yearly): one invoice per schedule and date, however often the run is repeated. **Reminders** go to the account's billing email at 1, 14 and 30 days overdue (Setting `ar_reminder_days` changes the days); each stage goes once. `php artisan ar:run` does both and is scheduled daily at 06:00.
- Reports (Finance Reports, Accounts receivable): invoice ageing, unapplied receipts and deposits, invoice register, reminder log.
- Voiding needs the accounting.post right as well as accounts.manage (it reverses a journal).

## Cost and profit centres

`php artisan migrate`, then `php artisan view:clear`. General Ledger, Cost and Profit Centres.

- Every journal line already carries department, cost centre, revenue (profit) centre, outlet and project (see Dimensions). Posting rules tag outlet and revenue centre on sales; manual journals choose them per line.
- **Allocation rules** share overhead that no centre was charged when it was posted (rent, utilities, head-office labour): choose the expense accounts, what to share between (departments, cost centres, profit centres, outlets, projects) and the basis: share of revenue, number of staff (departments), equal shares, or fixed weights. "Share out" a month runs every active rule; running a month again replaces its results. An account can be in only one active rule per kind of centre.
- Allocation is a management overlay and does not post to the ledger. The reports (Finance Reports, Cost and profit centres) show direct costs per centre, then allocated overhead, and add up to the ledger's profit; costs without that dimension appear as "Not assigned", and overhead not yet shared out as "Overhead not yet allocated". Allocation is by whole month, so run it for each month in the range. Users limited to some branches see direct costs only.
- Reports: departmental income statement, cost centre report, profit centre report, outlet profitability, project profitability, overhead allocation detail, labour cost by centre.

## Audit and internal controls

`php artisan migrate`, then `php artisan view:clear`. General Ledger, Audit and Controls; reports under Finance Reports, Audit and internal controls.

- **Authorisation limits**: the largest amount a role or a person may post a manual journal, approve a journal, approve a supplier invoice, approve or release a supplier payment batch, or approve a customer invoice past the credit limit. A limit on a person beats one on their role; with none set there is no limit, so nothing changes until you enter limits. Going over is refused (`OVER_LIMIT`) and logged.
- **Segregation of duties**: roles holding two rights that should be kept apart (raise and approve purchase orders, prepare and approve payments, post and close, change the chart and post, payroll manage and approve, HR and payroll, receive and adjust stock, approve invoices and release payment). A conflict can be accepted by someone else with a reason, optionally until a date. The "Same-person transactions" report lists invoices, payment batches and purchase orders where one person was on both sides (these are refused when Setting `require_second_approver` is on).
- **Suspicious activity**: a nightly scan (and "Scan now") raises an alert, once per finding, for manual journals entered after hours, large round-sum manual journals, backdated journals, bursts of reversals/voids by one person, repeated failed sign-ins from one address, reopened months and approvals refused for being over a limit. Thresholds are the Settings `alert_large_cents`, `alert_backdate_days`, `alert_reversal_count`, `alert_failed_logins`. An alert is reviewed with a note, by someone other than the person it is about.
- **Evidence**: files attached to journals, month-end closes, invoices and alerts are kept privately with their SHA-256, checked each time one is opened, and cannot be changed or deleted.
- **Transaction history** shows every audit-log entry for one record; the access log and user activity summary are reports. The audit log itself is append-only.

## Expenses: receipts, policy and reports (Finance slice 8)

- **Receipts**: the claimant attaches jpg, png or pdf files (6 MB each, 10 per claim) to a draft claim. Files are kept privately with a SHA-256 fingerprint, checked every time one is opened.
- **Suggestions**: the file is read for total, tax, date, receipt number and vendor, using (in order) your OCR service (Settings `ocr_url`, `ocr_key`), `pdftotext` for PDFs, and `tesseract` for pictures. Nothing is applied until the claimant presses "Use this suggestion". If no reader is installed the claim works as before.
- **Policy** (Expense Policy screen, `finance.manage`): a limit per claim and a "receipt needed above" amount per category, plus a default. A missing required receipt blocks submit. Flags (over the limit, same receipt picture, same person/date/amount/category, same receipt number) are stored on submit; approving a flagged claim needs a reason.
- **Reports** (group Expenses, `finance.view`): by branch, category, claimant, claims awaiting action, receipt compliance, policy exceptions, utilities and recurring bills.
- Run `php artisan migrate`. Tests: `tests/Feature/ExpenseReceiptsPolicyTest.php` (written, not yet run).

## Companies, intercompany and group accounts (Finance slice 9)

- **Companies** (Accounting > Companies and Intercompany): a company is a legal entity with its own currency. It owns sites; its books are the journal lines of those sites. Head-office lines (no site) and sites with no company belong to the **home company**. A site must trade in its company's currency. Run `php artisan migrate`.
- **Intercompany**: a charge or loan from one company to another posts a balanced entry in each company, in its own currency (due from / due to group companies, intercompany income and charges; a loan moves the bank accounts). The borrower's amount is converted with the approved exchange rate on that date, or typed in. Settling clears both sides against each company's bank account. Rate gain or loss on settlement is not posted.
- **Group reports** (Finance Reports > Group and consolidation; need access to every site): consolidated trial balance, income statement (a column per company and the group), balance sheet, intercompany balances, elimination schedule, company comparison, exchange rates used.
- **Translation**: the group currency is the reporting currency under Currencies. Balance sheet at the closing rate; income and expenses at the average of the rates on the first and last day. Intercompany accounts are removed; rate movements and any one-sided intercompany difference go to a **currency translation reserve** so the group always balances. Equity is translated at the closing rate, not historical rates, so treat the reserve as a management figure.
- Tests: `tests/Feature/GroupConsolidationTest.php` (written, not yet run).

## VAT posting, stock to ledger, credit limit approvals

- **Input VAT**: a supplier invoice now posts the VAT inside its stated total to the input VAT account (Dr VAT, Dr goods received, Dr/Cr price differences on the net, Cr payables on the full amount). Exempt suppliers post none. Invoices posted earlier carried the VAT inside price differences: run `php artisan ledger:vat-reclass` once to move it across (each invoice once; safe to repeat). Withholding tax is still only recorded on the invoice and held back at payment; it is not posted to the ledger.
- **Stock to ledger** (General Ledger > Stock to Ledger; reports under Finance Reports > Inventory to ledger): stock records against every inventory-class account, by site, as at a date. The difference is split into movements not yet posted, manual and other postings, and cost corrections; the rest is unexplained. A difference beyond the rounding tolerance (default 1.00) needs an explanation to sign. The page can post missing movements and, if you tick the box, make a signed reconciliation part of the month-end close checklist.
- **Credit limit increases** (Customers > Credit limit requests): raising a corporate account's limit creates a request that someone else approves, within their authorisation limit for "Approve a customer credit limit increase" (Audit and Controls). An increase can be temporary: it goes back to the old limit after its end date (`ar:run` does it daily). Lowering a limit is immediate. One request waits per account at a time.
- Run `php artisan migrate`. Tests: `tests/Feature/VatRecreditStockReconTest.php` (written, not yet run). Two existing tests were adjusted: `AccountingTest` (the price-difference case now uses an exempt supplier) and `ProgramsTest` (a higher limit now waits for approval).

## Document templates (Administration)
Administration > Document templates (permission `documents.manage`, owners and managers) designs how every printed document looks: LPO, GRN, supplier invoice, return to supplier, payment voucher, requisition, storage requisition, stock and storage transfers, stock sheet, write-off, production order, customer invoice and credit note, petty cash and expense vouchers, journal voucher, payslip, rota, event quotation, event invoice, ticket receipt and till shift summary (22 types, `App\Services\Documents\DocumentRegistry`). Each type has a standard layout; you can add several layouts per type (optionally for one site only), make one the default, and the Print button on the record offers the others. A layout sets paper (A4, A5, Letter, Legal, 80 mm roll), orientation, margins, font, colours, the header (logo, business details, title, extra text), which details/parties/totals and table columns print (with renamed labels and column order), table style, introduction, payment details, terms, footer, signature lines, watermark (automatic DRAFT/VOID) and the total in words. Texts accept `{company} {number} {date} {site} {title} {printed_by} {printed_at}`. The editor has a live preview that uses the newest real record (or made-up data). Business name, address, phone, email and tax PIN are set on the same page; the logo is the Back Office logo from Settings. All values are whitelisted or escaped; every change is audited and versioned. Printing goes to `/documents/{type}/{id}` and respects the permission and site access of the document (payslips need all-sites access). Customer invoices (`ar.print`) now use it. Event tickets with QR stubs, POS receipts and report screens keep their own designs. Run `php artisan migrate` first.

## Access control (Administration > Access control)

Roles are now **designations**: named sets of permissions stored in the database. The ten built-in roles are seeded from `config/backoffice.php` (the config stays as the factory template that "Reset to template" restores). `users.role` holds the designation code, so nothing else changed for existing users.

* **Designations**: create, edit, copy from another, switch off, delete (custom only). Each grant is *Allow* or *Deny* and can be limited by weekday and hours. **Owner** is protected: always everything, cannot be edited or switched off, never an extra designation.
* **People**: a main designation (Users page) plus extra designations with start/end dates and site scope, plus personal exceptions (Inherit / Allow / Deny) with a mandatory reason. A personal Allow must expire (default ceiling 90 days) and is enforced at evaluation time, so no clean-up job is needed. A *critical* Allow (money, access, personal data) waits for a second person.
* **Evaluation order** (`App\Services\Access\AccessEngine`): inactive account, owner (everything), security policy, personal Deny, personal Allow, designation Deny, designation Allow, default deny. `User::allows($perm, $siteId = null)` and the `perm:` middleware use it; `Simulate` shows which rule decides.
* **Protections**: you cannot change your own access, grant a permission you do not hold, give a role bigger than yours, edit a designation you hold, remove the last owner, or approve your own request. Edits use a version check, show an impact preview (who is affected, what is added, changed or removed) and need a reason.
* **Compare and copy**, **Simulate**, **Access audit** (`perm.*` entries in the audit log), **Access reviews** (snapshot, keep or revoke each person, close) and **Security policies** (owner-only permissions, override ceiling, second-person rule).
* Permissions: `access.view` (read) and `access.manage` (change); owners only by default.
* The permission catalogue is the list of codes the code checks (`config('backoffice.permissions')`); it is not editable in the UI because every code guards a screen. Till (POS) F_* permissions still come from POS role templates.
