# Mentor POS ⇄ Back Office sync contract — version 1

The POS **always initiates**. It works from the last verified configuration when the back office is unreachable and queues what
happened until it can be sent. Both sides must be safe to repeat any call.

Base path `/api/v1/sync`. Every call carries `Authorization: Bearer <site token>` (Back Office → Sites → New token; shown once, stored
as a SHA-256 hash). The site, not a user, is the caller. Errors are `{ "ok": false, "code": "...", "error": "..." }`.

## 1. Configuration (back office → POS)

`GET /config?have=<version>&terminal=<code>`
- Nothing published: `{ok, version: null, up_to_date: true}`.
- `have` equals the live version: `{ok, version, up_to_date: true}`.
- Otherwise `{ok, up_to_date: false, version, checksum, published_at, site, entities}`.

`entities` maps an entity name to rows, already filtered to this site (rows scoped to other sites are not sent):
`payment_type, movement_type, order_type, void_reason, currency, exchange_rate, service_fee, tax, house_account`. A row is
`{code, name, data{...}, site_ids[], is_active, effective_from, effective_to}` (UTC ISO times, null = open).

**Checksum.** `sha256( json(entities) )` where `entities` is decoded to plain arrays (an empty object equals an empty list), object
keys are sorted recursively (lists keep their order), and JSON is encoded with `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`.
The POS recomputes it and refuses a package that does not match. Versions only go up: a rollback is published as a **new** version, so a
POS ignores any version lower than the one it runs.

`POST /ack {terminal, version, result: applied|failed, error?}` — after applying (or failing to). Unknown/unpublished version → 404.
The POS remembers an unacknowledged apply and re-sends the ack on its next pull.

Effective windows are judged by the POS clock at use time, so a change scheduled for 18:00 takes effect at 18:00 even when offline.

## 2. Journal (POS → back office)

`POST /events {terminal, events: [{event_id, type, occurred_at, payload}]}` (≤ 500 per call)
→ `{ok, accepted[], duplicates[], rejected[{event_id, error}]}`.

`event_id` is the POS's stable id (`<type>:<local id>`), unique per site. An id already stored is a **duplicate** (success). A
**rejected** event is malformed and will never be accepted; the POS keeps it marked and does not retry. An **unknown type** is stored,
not projected, and reported as accepted (a newer POS must not be blocked by an older back office). Money is integer minor units.

| type | required payload | also used |
|---|---|---|
| `order.closed` | `order_id, closed_at, total_cents` | `order_type, waiter, table, guests, opened_at, currency, subtotal_cents, discount_cents, fee_cents, tax_cents, shift_id, config_version, lines[{name,qty,unit_price_cents,total_cents}]` |
| `order.voided` | `order_id, voided_at` | `reason, waiter` |
| `payment.succeeded` | `payment_id, order_id, amount_cents` | `method, tender_label, shift_id, paid_at, currency, reference` (reference = the merchant reference sent to the payment provider; used to match settlement statements) |
| `refund.issued` | `refund_id, payment_id, amount_cents` | `order_id, method, reason` |
| `shift.opened` | `shift_id, opened_at` | `cashier, opening_cents, open_note` |
| `shift.closed` | `shift_id, closed_at` | `expected_cents, counted_cents, variance_cents, note, count_result (exact/short/over), count_attempts, counts[{attempt, amount_cents, at}], shortage_cents, surplus_cents` |
| `cash.movement` | `movement_id, type, amount_cents` | `shift_id, reason` |
| `attendance.clock_in`, `attendance.clock_out` | `session_id, employee_code` | `employee_name, source, at` (`session_id` is the POS attendance session's uuid; `employee_code` is the back-office employee number, null for a person made on the POS, whose events the back office keeps but does not project) |

Events may arrive in any order. The back office upserts on the POS's ids and recomputes a sale's paid/refunded amounts from its payment
rows, so a payment arriving before its order, or a retry, never double-counts.

## 3. Heartbeat

`POST /heartbeat {terminal, app_version, active_version, pending_events}` → `{ok, latest_version, server_time, api_version}`.
Feeds the Sites screen (stale after 15 minutes, config behind, events queued).

## Compatibility
Fields may be added; existing ones keep their meaning within version 1. A breaking change gets `/api/v2` with both served until every
site has moved.


## price_list and list_price (11d)

`price_list`: data `is_default`, `priority`, `days` ("1,2,…" ISO weekdays), `starts_at`/`ends_at` (HH:MM). `list_price`: data `price_list` (the list's code), `sku`, `size` (name or null), `price`. The POS matches items by SKU and sizes by name, replaces the prices of each list it received, and judges each list's effective window at sale time.


## price_category (11e)

`price_category`: data `price_list` (list code). `order_type` data `price_category` names the category its POS type starts on.

## house accounts and line detail (11f)

`house_account` data: `kind` (staff | complimentary | other), `employee` (POS staff name, staff only), `debt_limit`, `notes`. The POS adopts a matching existing account (same employee, or same name and kind) and stores the Back Office code as its external code.

`order.closed` lines gain `sku`, `category` (first category the item is listed under) and `size`. New events: `house.charge` and `house.repayment` with `entry_id`, `account_code` (null for a POS-made account), `account_name`, `kind`, `employee`, `amount_cents`, `order_id`, `method`, `note`, `shift_id`, `at`. A repeated `order.closed` replaces that sale's lines.

## category and item (11g)

`category`: `code`, `name`, data `parent` (a category code or null), `position`, `color`, `is_light`. `item`: `code` (the SKU), `name`, data `categories` (list of category codes; empty = top level), `position`, `course`, `description`, `icon`, `barcode`, `allergens` (comma text), `size_scale`, `modifier_groups` (POS codes; blank = leave as on the POS), `is_weighed`, `is_splittable`. Both are global (no site scope). The POS adopts by code/SKU (case-insensitive), removes owned categories no longer active, and switches off owned items no longer active. Export/import file: `format: "mentor-pos-catalog-1"`.

## Size scales and modifier groups (11i)

Package entities `size_scale` and `modifier_group` (both unscoped). `size_scale.data.sizes` is text, one size per line, a trailing `*` marks the default. `modifier_group.data` has `min_select`, `max_select` (blank = no limit), `is_optional_for_all` and `options`, text with one option per line: `Name | extra price | default`. Items reference them by code: `item.data.size_scale` (a `size_scale` code) and `item.data.modifier_groups` (list of `modifier_group` codes; a comma string and POS codes from 11g are still accepted). The POS adopts a record with the same lower-case code, stores the sent code in `external_code`, matches sizes and options by name, and removes scales and groups that left the package when no item uses them. A blank item field leaves the POS value alone. The catalog export format gains `size_scales` and `modifier_groups` (format name unchanged; older files import without them).

## item_availability and price_override (11j)

Both are scoped entities, so a POS receives only the rows for its own site (or for all sites). `item_availability.data`: `item` (an item code), `available` (false = not sold at this site; rows with `available: true` are ignored). `price_override.data`: `item`, optional `size` (name), `price`. The POS applies active rows with every package: unavailable items get `is_active = false`; an override sets the price of the item (all sizes when `size` is blank) on every Back Office-owned price list. Effective dates on these rows are not evaluated by the POS.

## movement_type and order_type behaviour (11k)

`movement_type.data`: `direction` (`in` deposit / `out` withdrawal), `requires_reason`, `requires_approval`, `requires_reference`. When at least one active type exists for a direction the POS requires one to be chosen; `cash.movement` journal events carry `type_code`, `type_name` and `reference`. `order_type.data.pos_type` maps to POS types (`takeout` and `delivery` run as POS `take_out`; a delivery order prefers a `delivery` type); `order.closed` events carry `order_type_code`. `service_fee` false on the order type suppresses the service charge for orders of that type; `requires_customer` makes the POS refuse a named order with no name or phone.

## 4. Staff (back office → POS), added in 13a

`GET /staff?have=<checksum>&terminal=<code>` → `{ok, up_to_date: true, checksum}` when `have` equals the current checksum, otherwise
`{ok, up_to_date: false, checksum, staff[], server_time}`.

`staff[]` lists everyone assigned to this site today or in the last 400 days, so a revocation is explicit:
`{code, name, role, permissions[], pin_hash, is_active}`. `code` is the employee number (stable). `pin_hash` is a bcrypt hash and is `null`
when the person may not sign in; `is_active` is true only when the employee is active, inside their start/end dates, assigned to this site
today, on an active POS role template and holding a PIN. `permissions[]` is empty when not active. `checksum` is the same canonical
`sha256` as for configuration, over `staff[]`; the POS refuses a list that does not match.

The POS applies the list as follows. Only people carrying a back-office `code` are managed; people made on the POS are never touched. A listed
active person is created or updated; a listed inactive person, and any back-office person no longer listed, is switched off, loses all
permissions and has open sessions ended. Applying the same list twice changes nothing. When the back office cannot be reached the last list stays
in force, optionally limited by `POS_STAFF_MAX_AGE_HOURS` (0 = no limit): past that many hours without confirmation, synced people cannot
sign in until the next successful pull. Revocation therefore reaches a connected POS at its next sync run (run `sync:run` every minute or two).

## Customer programmes (15a)
Site-token endpoints under `/api/v1/sync`. Every write carries `key` (idempotency, 8+ chars); a repeat returns the first answer with `repeat: true`.
- `GET customers?have=<checksum>` → `{checksum, customers[], max_age_hours}` or `up_to_date`. No contact data. Accounts carry `offline_limit_cents`, `available_as_of_cents`, `people[]`; loyalty carries `points_as_of`.
- `POST accounts/authorize {ref, amount_cents, order_ref, key}` → `approved`, `available_cents` or `code` (OVER_LIMIT, OVER_PERSON_LIMIT, ON_HOLD, UNKNOWN).
- `POST vouchers/check {code, order_total_cents}`, `vouchers/redeem {code, order_ref, order_total_cents, key}`, `vouchers/reverse {key, reason}`.
- `GET gift-cards/{number}?pin=`, `POST gift-cards/activate {amount, tender, key, pin?}`, `gift-cards/redeem {number, pin?, amount_cents, order_ref, key}`, `gift-cards/refund {key, reason}`.
- `GET loyalty/{ref}`, `POST loyalty/redeem {ref, points, order_ref, key}`, `loyalty/reverse {key, reason}`.
- `order.closed` payload may include `customer` (customer number or card). A card of an authorised person resolves to the company. Method `account` on a payment creates a charge.

## Bookings (15b)
- `GET /api/v1/sync/bookings?have=<checksum>` → `{checksum, order_type: "banquet", venues[], reservations[], events[]}` or `{up_to_date: true}`. Reservations are today's and tomorrow's (site time) that are confirmed or seated: `number, guest, party_size, starts_at (UTC), venue, table, status, notes`. Events are confirmed ones ending in the future and starting within 15 days: `number, name, kind, venue, starts_at, ends_at, guests, customer (number), customer_name, dietary_notes`. No phone numbers or money.
- `POST /api/v1/sync/reservations/seat {number, table?}` → `{ok, number, status: "seated", repeat}`. Seating twice answers `repeat: true`; a cancelled or unknown reservation answers 409 / 404.
- `order.closed` payload may include `event` (the event number). It links the sale to the event if the event belongs to the site and is confirmed, completed or invoiced; otherwise it is ignored.

## Exchange rate on a sale (16b)

`order.closed` may carry an optional `fx` object: `{"from": "USD", "to": "KES", "rate": "129.50"}` meaning 1 `from` = `rate` `to`. It is used only when `from` is the sale's `currency` and `to` is the back office reporting currency; otherwise the back office uses its approved rate at `closed_at`. A malformed rate is ignored. Without `fx` nothing changes for existing tills.

## Refunds, ordering and bad events (Phase 8)

- A `refund.issued` event may arrive before the `payment.succeeded` it refunds (offline tills, retries). It is kept as a row in `sale_refunds` (unique per site + `refund_id`) and the sale's `refunded_cents` is recomputed from those rows whenever either event arrives. Arrival order never changes the result.
- Replays are safe: an `event_id` already stored for the site is answered under `duplicates` and changes nothing. Send the same batch again after any timeout.
- The response lists `accepted`, `duplicates` and `rejected` (`event_id`, `error`). A rejected event is never retried successfully; the terminal must show it to a manager. An event that is valid in shape but cannot be applied (for example an unparseable date inside the payload) is stored with status `failed` and shows in Data checks.
- Batches larger than `backoffice.sync.max_batch` (500) are refused whole with HTTP 413 `BATCH_TOO_LARGE`; split and resend.

## Reservations: online bookings, host stand, tills (Phase 9)

**Back Office -> till** `GET /api/v1/sync/bookings` now lists, for today and tomorrow (site time): requested, confirmed and seated reservations, plus cancelled / no-show / completed ones changed in the last two days, so a till learns of cancellations. Each row: `number, guest, party_size, starts_at (UTC), duration_min, venue, table, status, notes, phone, source (staff|online|pos), pos_ref, arrived_at, seated_at`. The guest's phone is included so the host can ring a late guest; email and money never leave.

**Till -> Back Office** event `reservation.synced`: `{ref, status, starts_at, guest?, phone?, party_size?, duration_min?, table?, notes?, arrived_at?, seated_at?, cancel_reason?}`.
- `ref` is the Back Office number (`RSV-...`) for a booking the till took from the feed, or `P-<till id>` for one made at the till. The first event for a `P-` ref creates the reservation (source `pos`); the Back Office later returns it in the feed with its own number and the same `pos_ref`.
- `status` is the till's word: `booked|requested|seated|completed|canceled|no_show`. A reservation only moves forward (confirmed -> seated -> completed); cancelled, no-show and completed are final. An older or repeated event is a no-op.
- Arrival is `arrived_at`, not a status. An unknown `RSV-` number is stored as an `ignored` event.
- The Back Office is the master for bookings it holds: a time or party change there reaches the till on the next pull, unless the party is already seated at the till.

## Deposits and guest messages (Phase 9b)

**Back Office -> till** each reservation row in `GET /api/v1/sync/bookings` also carries `deposit_status (none|due|paid|refund_due|refunded|forfeited|waived|lapsed), deposit_cents (asked), deposit_due_at (UTC, while due), deposit_held_cents, deposit_entries[] {id, type received|refund|forfeit, amount_cents, method}`. The till mirrors `received` and `refund` entries into its own deposit ledger with idempotency key `bo:<number>:<entry id>`, so a repeated pull never double-counts. Back Office is the master for deposits: the till never sends deposit entries back, and the guest's email is never sent. Deposits are asked by Back Office rules (day, date range, time, area, party size); the amount and refund terms are copied onto the booking when it is made. Staff record money received or returned in Back Office (it is not collected automatically). Guest SMS / WhatsApp / email are sent from Back Office only.

## Kitchen rules and customer display steps (Phase 10)

Two new configuration entities travel in the package (nothing else changes on the wire):
- `kitchen_setting` (one active row per site): data `serve_mode` (`auto` = a ready item becomes served by itself after `auto_serve_seconds`, 0 = at once; `dispatch` = it stays Ready until the dispatch screen serves it), `auto_serve_seconds`, `require_chef` (an item cannot start or be bumped without a chef on it), `display_hold_seconds` (how long a finished collection/delivery order stays on the customer display).
- `display_step`: the steps a collection or delivery order shows on the customer display. data `position`, `trigger` (`received` = sent to the kitchen, `preparing` = a chef started, `ready` = every item ready, `manual` = staff confirm on the dispatch screen), `applies_to` (`both|collection|delivery`). Steps run strictly in order. Without rows the till uses Received, Preparing, Ready.
Chefs are till staff holding the permission `KITCHEN_COOK`. Item states on the till are now queued -> cooking ("Preparing") -> ready -> served. The Back Office does not receive chef data yet.

## Events added for reports (Phase 11 reports)
All carry the usual `event_id`, `type`, `occurred_at`. Repeats are harmless (keyed by the ids below); out-of-order arrival is handled.
- `tip.recorded` — `tip_id`, `kind` (tip|charity), `amount_cents`, `order_id`, `payment_id`, `method`, `tender_label`, `currency`, `shift_id`, `waiter`, `recorded_by`, `at`.
- `tip.cancelled` — `tip_id`, `voided_at`, `reason`. May arrive before `tip.recorded`; the cancellation is kept.
- `writeoff.recorded` — `line_id`, `order_id`, `source` (deleted|complimentary), `item`, `sku`, `category`, `qty`, `value_cents` (menu price), `reason`, `comment`, `bearer_type` (house|waiter|employee), `bearer`, `by`, `order_type`, `at`. Staff meals are those with `bearer_type = employee`.
- `kitchen.prepared` — `line_id`, `order_id`, `item`, `qty`, `chef`, `chef_code`, `cooking_at`, `ready_at`. Sent once, when an item first becomes ready with a chef on it.
- `fiscal.receipt` — `receipt_id`, `order_id`, `plugin_id`, `status`, `attempts`, `reference`, `error`, `created_at`, `submitted_at`, `at`. The newest `at` wins, so a late older status never undoes a newer one.
Older tills that do not send these simply leave the matching reports empty.

## Look and feel entities

- `category.data.image`, `item.data.image`: sha1 of a picture in the package's `menu_image` rows (`code` = sha1, `data.image` = `data:image/jpeg;base64,...`, 400x300). `item.data.color`, `category.data.color`: `#rrggbb`.
- `quick_menu`: `data.items` = item codes in display order, `data.position`. When any active quick menu exists the POS replaces its own tabs.
- `theme`: `data.preset` (classic|dark|contrast|warm|forest), optional `primary|accent|background|surface|text` (#rrggbb), `button_shape` (square|rounded|soft), `text_size` (small|normal|large|xlarge), `tile_size` (compact|normal|large), `item_style` (picture|plain), `font` (default|system|serif|rounded). The POS evaluates effective dates itself, so a theme can switch on while offline.


### Heartbeat answer: `till_writeoffs`
Cash shortages a Back Office manager wrote off (or put on someone other than the cashier), from the last 60 days: `[{id, pos_shift_id, amount_cents, outcome}]`. The till clears each from the cashier's staff account once; it recognises one it has applied by `id`.
