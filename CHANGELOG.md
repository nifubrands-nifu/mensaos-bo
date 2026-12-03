## 2026-11-30e
- Online reservations: guests can pick one table, or several to sit together, on the floor plan of the area (switch in Online booking settings). The extra tables are held, so staff cannot give them to someone else.
- Branding of the guest pages: logo, cover picture, photo gallery, main and highlight colours, light/dark, lettering, corner shape for the booking page (Banqueting > Online booking) and for each QR menu / ordering website (Design tab), plus a menu layout (list, two-column grid, large cards).
- Test print: Test print buttons on the devices list and on each production place route, and "Test print all printers at this site" on Tools > Devices & printers.
- Migration 2028_12_08_000001 (brand_images, reservation_tables): run php artisan migrate.

## 2026-11-30c
- Migration rollback: sqlite index drops on journal_lines dimension columns; SecurityTest public-route list; loyalty codes may be 1 character; allergen groups auto-code; delivery lead-time fields optional; reconciliation test dates.

## Real-time till link, status lights, item pictures
- **Device save fixed**: saving a device with printer-routing multiselects (e.g. receipt printer) no longer crashes with `Undefined array key "options_from"`.
- **Production place**: the store is now a drop-down of the stores already created in Inventory (no typing a code).
- **Status lights**: Tools > Devices shows a green/red light per till; click for details (online since / offline since, last contact, version, pending events, last error). A light chip also sits in the page header. New column `terminals.online_since` (run `php artisan migrate`).
- Heartbeat now returns `marks` (config, staff, device commands, online orders, bookings) so a till can see in one cheap call that something changed.
- Starter menu: every third item gets a generated placeholder picture (needs PHP GD). Upload real photos on the item edit page; the seeder still skips a database that already has items.

## Tools in the sidebar; starter printers
- Administration now has **Tools: devices & printers** (Devices & printers, Production place setup, Device status & test print). The pages existed but had no sidebar link.
- The starter data (`StarterSetupSeeder`) now also creates virtual receipt, kitchen and bar printers and links them to the Kitchen and Bar production places, so a new till has somewhere to print. Replace them with the real printers. The seeder still skips a database that already has items, so on an existing install add devices from the new menu.

## Sidebar links fixed
- The Online ordering & QR group (Websites & QR codes, Web menus, Delivery zones, Online orders) was never added to the sidebar; it is now under Sales Management. Also added: CRM > Programme options and Two-step sign-in.

## Surcharges on website orders (round 6)
- A signed-in member's website order now carries campaign surcharges: the quote shows `surcharge`, the total includes it, and the order sends `loyalty.surcharge_cents` to the till. Guests who are not signed in get no campaign.
- Custom discounts stay a till-only action (a cashier decision).

## Campaign conditions and actions from the loyalty guide (round 5)
- **New conditions**: coupon (the guest holds an issued voucher whose campaign tag matches; it is spent once when the order closes, keyed so a repeat cannot spend two) and gift-card series (the order is paid with a card of that series).
- **New actions**: discount on chosen items or categories (percent or per-item amount, optionally with modifiers), surcharge amount, surcharge percent (with cap), custom discount (grants the cashier an allowance up to a percent), top up wallets on a schedule, zero out points on a schedule.
- **Scheduled actions** run from `php artisan loyalty:periodic` (hourly): every active member who passes the guest conditions, once per campaign version, day and action. A failed run retries after the action's wait and is reported after three attempts.
- Gift cards have an optional `series`; `gift-cards/{number}` returns it and activation can set it. The quote accepts `gift_card_series` and per-line `mod_cents`.
- **Programme options** page (Loyalty studio): tills keep all guests or only guests served at that store; SMS credit alert (hourly check, once a day); policy that owners and settings/user managers must use two-step sign-in; birthday lists per store (every 1 to 45 days, with a test send; `loyalty:birthdays` daily).
- **Phone lookup with a code** for guests without a card: `POST api/v1/sync/customers/assist/start` and `/verify`. Same answer for known and unknown numbers; codes last 5 minutes, 5 tries, one use.
- **Two-step sign-in (TOTP)** for back-office users: set up at `/account/mfa`, code asked after the password, a code cannot be reused, and users the policy covers are held on the set-up page until they enrol.
- Limits: surcharges and custom discounts are not applied to website orders; the till has no screen yet to type a custom discount or to send a gift-card series; the SMS balance read is for Africa's Talking only.

## Loyalty on the websites, and more campaign conditions
- **Website sign-in** (same emailed code as the loyalty app): creates the guest's record in the central customer database and their rewards account the first time, with marketing consent only if ticked. A typed-in phone number never unlocks anyone's rewards.
- **Combos** apply to every guest; **campaign offers, gifts, bonus points and points redemption** apply to a signed-in member, priced by the same engines as the tills. Points are spent when the order is placed and returned if it is cancelled or its payment fails. The order carries the member and offers to the till, which books points and offers when it closes.
- Phone given at checkout is added to the member's central record.
- New campaign conditions from the loyalty guide: schedule (weekdays, day of month, yearly date), days since last visit, days since first activity, outlet, wallet balance, items bought over a period, another campaign applied; new action: cashier prompt.

## Opening hours for website orders
- New **Opening hours** tab per website: hours for each day in the outlet's time zone, overnight closing supported, and "stop taking orders N minutes before closing". Outside the hours the page says when it opens next and orders are refused by the server. No hours saved means always open. Website orders and their payments do not depend on till shifts.
- Fix: saving the Design, Orders & payments and Dine-in tabs no longer fails on the Main fields.

