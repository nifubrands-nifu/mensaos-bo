<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\BqPackage;
use App\Models\CorporateAccount;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Event;
use App\Models\EventInvoice;
use App\Models\EventLedger;
use App\Models\EventLine;
use App\Models\EventQuote;
use App\Models\Reservation;
use App\Models\Site;
use App\Models\User;
use App\Models\Venue;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Events: enquiry, quotation (kept exactly as issued), confirmation against a deposit, the money held for the event, completion with the final
 * head count, and one invoice. The balance held is the sum of the event ledger; nothing is edited, only added to or reversed.
 */
class EventService
{
    public const KINDS = ['wedding' => 'Wedding', 'corporate' => 'Corporate', 'birthday' => 'Birthday', 'conference' => 'Conference', 'other' => 'Other'];

    public const STATUSES = ['enquiry' => 'Enquiry', 'quoted' => 'Quoted', 'confirmed' => 'Confirmed', 'completed' => 'Completed', 'invoiced' => 'Invoiced', 'cancelled' => 'Cancelled'];

    public const TRANSITIONS = ['enquiry' => ['quoted', 'cancelled'], 'quoted' => ['confirmed', 'enquiry', 'cancelled'], 'confirmed' => ['completed', 'cancelled'], 'completed' => ['invoiced']];

    private function fail(string $field, string $msg): never
    {
        BookingService::fail($field, $msg);
    }

    private function bad(string $msg, string $code = 'BAD_STATE'): never
    {
        throw new ApiError($msg, $code, 409);
    }

    // ------------------------------------------------------------ money

    public function held(Event|int $e): int
    {
        return (int) EventLedger::where('event_id', $e instanceof Event ? $e->id : $e)->sum('amount_cents');
    }

    /** @param iterable<array{description:string,qty:float|int|string,per_guest:bool,unit_price_cents:int,tax_bp:int,kind?:string}> $lines */
    public static function totals(iterable $lines, int $guests): array
    {
        $sub = $tax = 0;
        $out = [];
        foreach ($lines as $l) {
            $l = is_array($l) ? $l : $l->toArray();
            $qty = ! empty($l['per_guest']) ? $guests : (float) $l['qty'];
            $net = (int) round($qty * (int) $l['unit_price_cents']);
            $t = (int) round($net * (int) $l['tax_bp'] / 10000);
            $sub += $net;
            $tax += $t;
            $out[] = ['kind' => $l['kind'] ?? 'other', 'description' => $l['description'], 'per_guest' => ! empty($l['per_guest']), 'qty' => $qty, 'unit_price_cents' => (int) $l['unit_price_cents'], 'tax_bp' => (int) $l['tax_bp'], 'net_cents' => $net, 'tax_cents' => $t];
        }

        return ['lines' => $out, 'subtotal' => $sub, 'tax' => $tax, 'total' => $sub + $tax];
    }

    public function workingTotals(Event $e): array
    {
        return self::totals(EventLine::where('event_id', $e->id)->orderBy('sort')->orderBy('id')->get(), $this->guestsFor($e));
    }

    public function guestsFor(Event $e): int
    {
        return (int) ($e->guests_guaranteed ?: $e->guests_expected);
    }

    /** The head count the invoice will bill: the larger of the count on the day and the number guaranteed. */
    public function billedGuests(Event $e, EventQuote $q): int
    {
        return max((int) $e->guests_final, (int) ($e->guests_guaranteed ?: $q->guests));
    }

    /** The most that can be paid in: the quotation total, or once the event is done, what the invoice will come to. */
    public function payable(Event $e, EventQuote $q): int
    {
        return $e->status === 'completed' ? self::totals($q->lines, $this->billedGuests($e, $q))['total'] : (int) $q->total_cents;
    }

    public function currentQuote(Event $e): ?EventQuote
    {
        return EventQuote::where('event_id', $e->id)->whereIn('status', ['issued', 'accepted'])->orderByDesc('version')->first();
    }

    // ------------------------------------------------------------ events

    public function create(User $by, array $in): Event
    {
        BookingService::need($by, 'bookings.manage');
        $siteId = (int) ($in['site_id'] ?? 0);
        if (! $siteId || ! Site::whereKey($siteId)->exists()) {
            $this->fail('site_id', 'Choose the site.');
        }
        BookingService::scope($by, $siteId);
        $key = trim((string) ($in['key'] ?? '')) ?: null;
        if ($key && ($same = Event::where('request_key', $key)->first())) {
            return $same;
        }
        $d = $this->validated($siteId, $in);
        $d['customer_id'] = BookingService::customer($in['customer'] ?? '', true)->id;
        $d['corporate_account_id'] = $this->accountFor($d['customer_id'], ! empty($in['bill_to_account']));

        return DB::transaction(function () use ($by, $siteId, $d, $key) {
            $e = Event::create($d + ['site_id' => $siteId, 'number' => DocumentNumbers::next('EVT', $siteId), 'status' => 'enquiry', 'request_key' => $key, 'created_by' => $by->id]);
            Audit::record('event.create', 'event', $e->id, null, ['number' => $e->number, 'name' => $e->name, 'starts_at' => $e->starts_at->toIso8601String()], null, $siteId);

            return $e;
        });
    }

    /**
     * An in-house ticketed event (wine tasting, Valentine dinner, brunch): the site hosts it and sells tickets to its own guests. There is no customer
     * to quote, so it is created already confirmed and ticketing is switched on; ticket types, prices and packages are set on its Tickets page.
     */
    public function createTicketed(User $by, array $in): Event
    {
        BookingService::need($by, 'bookings.manage');
        $siteId = (int) ($in['site_id'] ?? 0);
        $site = Site::find($siteId);
        if (! $site) {
            $this->fail('site_id', 'Choose the site.');
        }
        BookingService::scope($by, $siteId);
        $key = trim((string) ($in['key'] ?? '')) ?: null;
        if ($key && ($same = Event::where('request_key', $key)->first())) {
            return $same;
        }
        $venue = Venue::where('id', (int) ($in['venue_id'] ?? 0))->where('site_id', $siteId)->where('is_active', true)->first();
        if (! $venue) {
            $this->fail('venue_id', 'Choose a venue at this site.');
        }
        $cap = max($venue->seated_capacity, (int) $venue->standing_capacity);
        $tickets = ($in['ticket_capacity'] ?? '') === '' ? null : $in['ticket_capacity'];
        if ($tickets !== null && (! is_numeric($tickets) || (int) $tickets < 1 || (int) $tickets > $cap)) {
            $this->fail('ticket_capacity', 'The most tickets must be between 1 and '.$cap.' for this venue.');
        }
        $d = $this->validated($siteId, $in + ['guests_expected' => $tickets ?? $cap, 'kind' => 'other']);
        $channel = ($in['sales_channel'] ?? 'both') === 'online' ? 'online' : 'both';
        $name = 'In-house events - '.$site->code;
        $customer = Customer::where('display_name', $name)->where('type', 'company')->first();
        if (! $customer) {
            $customer = Customer::create(['type' => 'company', 'display_name' => $name, 'status' => 'active', 'source' => 'event', 'created_by' => $by->id]);
            $customer->update(['number' => 'CUS-'.str_pad((string) $customer->id, 6, '0', STR_PAD_LEFT)]);
        }

        return DB::transaction(function () use ($by, $siteId, $d, $key, $customer, $tickets, $channel) {
            Venue::lockForUpdate()->find($d['venue_id']);
            $this->checkVenue($d['venue_id'], $d['starts_at'], $d['ends_at'], null);   // the same hall cannot hold two events at once
            $e = Event::create($d + ['site_id' => $siteId, 'customer_id' => $customer->id, 'number' => DocumentNumbers::next('EVT', $siteId), 'status' => 'confirmed', 'confirmed_at' => now(), 'request_key' => $key,
                'created_by' => $by->id, 'is_ticketed' => true, 'ticket_capacity' => $tickets === null ? null : (int) $tickets, 'sales_channel' => $channel]);
            Audit::record('event.create_ticketed', 'event', $e->id, null, ['number' => $e->number, 'name' => $e->name, 'starts_at' => $e->starts_at->toIso8601String()], null, $siteId);

            return $e;
        });
    }

    private function accountFor(int $customerId, bool $wanted): ?int
    {
        if (! $wanted) {
            return null;
        }
        $a = CorporateAccount::where('customer_id', $customerId)->first();
        if (! $a || $a->status !== 'active') {
            $this->fail('bill_to_account', 'This customer has no active corporate account.');
        }

        return $a->id;
    }

    private function validated(int $siteId, array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            $this->fail('name', 'Name the event.');
        }
        $kind = $in['kind'] ?? 'other';
        if (! isset(self::KINDS[$kind])) {
            $this->fail('kind', 'Choose the kind of event.');
        }
        $venue = Venue::where('id', (int) ($in['venue_id'] ?? 0))->where('site_id', $siteId)->where('is_active', true)->first();
        if (! $venue) {
            $this->fail('venue_id', 'Choose a venue at this site.');
        }
        $start = BookingService::when($siteId, $in['date'] ?? '', $in['start_time'] ?? '', 'date');
        $end = BookingService::when($siteId, $in['date'] ?? '', $in['end_time'] ?? '', 'end_time');
        if ($end->lte($start)) {
            $end->addDay();                                                                      // past midnight
        }
        if (($end->timestamp - $start->timestamp) > 24 * 3600) {
            $this->fail('end_time', 'An event runs at most 24 hours.');
        }
        if ($start->lt(now()->subMinutes(15))) {
            $this->fail('date', 'That time has already passed.');
        }
        $g = $in['guests_expected'] ?? null;
        $cap = max($venue->seated_capacity, (int) $venue->standing_capacity);
        if (! is_numeric($g) || (int) $g < 1 || (int) $g > $cap) {
            $this->fail('guests_expected', 'Enter the number of guests (1 to '.$cap.' for this venue).');
        }
        $guar = ($in['guests_guaranteed'] ?? '') === '' ? null : $in['guests_guaranteed'];
        if ($guar !== null && (! is_numeric($guar) || (int) $guar < 1 || (int) $guar > $cap)) {
            $this->fail('guests_guaranteed', 'The guaranteed number must be between 1 and '.$cap.'.');
        }
        foreach (['dietary_notes', 'notes'] as $f) {
            if (mb_strlen(trim((string) ($in[$f] ?? ''))) > 500) {
                $this->fail($f, 'That note is too long (500 characters).');
            }
        }

        return ['venue_id' => $venue->id, 'name' => $name, 'kind' => $kind, 'starts_at' => $start, 'ends_at' => $end, 'guests_expected' => (int) $g, 'guests_guaranteed' => $guar === null ? null : (int) $guar,
            'dietary_notes' => trim((string) ($in['dietary_notes'] ?? '')) ?: null, 'notes' => trim((string) ($in['notes'] ?? '')) ?: null];
    }

    /** Change an enquiry or a quoted event. A quoted event that changes goes back to enquiry: the offer on the table no longer matches. */
    public function update(User $by, Event $e, array $in): Event
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        $d = $this->validated($e->site_id, $in);

        return DB::transaction(function () use ($by, $e, $d, $in) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if (! in_array($e->status, ['enquiry', 'quoted'], true)) {
                $this->bad('A confirmed event is changed by rescheduling or amending, not editing.');
            }
            if (isset($in['bill_to_account'])) {
                $d['corporate_account_id'] = $this->accountFor($e->customer_id, (bool) $in['bill_to_account']);
            }
            $before = $e->only(['name', 'venue_id', 'starts_at', 'ends_at', 'guests_expected', 'guests_guaranteed', 'status']);
            $e->update($d);
            if ($e->status === 'quoted') {
                $this->withdrawQuote($e);
            }
            Audit::record('event.update', 'event', $e->id, $before, $e->only(array_keys($before)), null, $e->site_id);

            return $e;
        });
    }

    private function withdrawQuote(Event $e): void
    {
        EventQuote::where('event_id', $e->id)->where('status', 'issued')->update(['status' => 'superseded']);
        $e->update(['status' => 'enquiry', 'deposit_required_cents' => 0]);
    }

    /** After confirming: the date, venue or time may move, with a reason, if the new slot is free. */
    public function reschedule(User $by, Event $e, array $in, string $reason): Event
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason for moving the event.');
        }
        $d = $this->validated($e->site_id, $in + ['name' => $e->name, 'kind' => $e->kind, 'guests_expected' => $e->guests_expected]);

        return DB::transaction(function () use ($e, $d, $reason) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if ($e->status !== 'confirmed') {
                $this->bad('Only a confirmed event can be rescheduled.');
            }
            Venue::lockForUpdate()->find($d['venue_id']);
            $this->checkVenue($d['venue_id'], $d['starts_at'], $d['ends_at'], $e->id);
            $before = $e->only(['venue_id', 'starts_at', 'ends_at']);
            $e->update(['venue_id' => $d['venue_id'], 'starts_at' => $d['starts_at'], 'ends_at' => $d['ends_at']]);
            Audit::record('event.reschedule', 'event', $e->id, $before, $e->only(array_keys($before)), $reason, $e->site_id);

            return $e;
        });
    }

    /** After confirming: the guaranteed number may go up, and the notes may change. Going down needs reason and comes off the contract only by a new quote, so it is refused. */
    public function amend(User $by, Event $e, array $in): Event
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);

        return DB::transaction(function () use ($e, $in) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if ($e->status !== 'confirmed') {
                $this->bad('Only a confirmed event can be amended.');
            }
            $patch = [];
            if (($in['guests_guaranteed'] ?? '') !== '') {
                $g = $in['guests_guaranteed'];
                $v = Venue::find($e->venue_id);
                $cap = max((int) $v?->seated_capacity, (int) $v?->standing_capacity);
                if (! is_numeric($g) || (int) $g < $this->guestsFor($e) || (int) $g > $cap) {
                    $this->fail('guests_guaranteed', 'After confirming, the guaranteed number can only go up (to at most '.$cap.').');
                }
                $patch['guests_guaranteed'] = (int) $g;
            }
            foreach (['dietary_notes', 'notes'] as $f) {
                if (array_key_exists($f, $in)) {
                    if (mb_strlen(trim((string) $in[$f])) > 500) {
                        $this->fail($f, 'That note is too long (500 characters).');
                    }
                    $patch[$f] = trim((string) $in[$f]) ?: null;
                }
            }
            $before = $e->only(array_keys($patch));
            $patch && $e->update($patch);
            Audit::record('event.amend', 'event', $e->id, $before, $patch, null, $e->site_id);

            return $e;
        });
    }

    private function checkVenue(int $venueId, Carbon $from, Carbon $to, ?int $self): void
    {
        $b = app(BookingService::class);
        $other = $b->eventsIn($venueId, $from, $to, $self);
        if ($other->isNotEmpty()) {
            $this->bad('The venue is already held by '.$other->first()->number.' ('.$other->first()->name.') at that time.', 'VENUE_BUSY');
        }
        $res = Reservation::where('venue_id', $venueId)->whereIn('status', ['confirmed', 'seated'])->where('starts_at', '<', $to)->get()->filter(fn ($r) => $r->starts_at->copy()->addMinutes($r->duration_min) > $from);
        if ($res->isNotEmpty()) {
            $this->bad('The venue has '.$res->count().' table reservation(s) at that time.', 'VENUE_BUSY');
        }
    }

    // ------------------------------------------------------------ quotation lines

    private function editable(Event $e): Event
    {
        $e = Event::lockForUpdate()->findOrFail($e->id);
        if (! in_array($e->status, ['enquiry', 'quoted'], true)) {
            $this->bad('The quotation of a '.strtolower(self::STATUSES[$e->status]).' event is fixed.');
        }

        return $e;
    }

    private function lineData(array $in): array
    {
        $desc = trim((string) ($in['description'] ?? ''));
        if ($desc === '' || mb_strlen($desc) > 200) {
            $this->fail('description', 'Describe the line.');
        }
        $kind = $in['kind'] ?? 'menu';
        if (! in_array($kind, ['menu', 'venue', 'service', 'other'], true)) {
            $this->fail('kind', 'Choose the kind.');
        }
        $perGuest = ! empty($in['per_guest']);
        $qty = $perGuest ? 1 : ($in['qty'] ?? 1);
        if (! is_numeric($qty) || (float) $qty <= 0 || (float) $qty > 100000) {
            $this->fail('qty', 'Enter a quantity above zero.');
        }

        return ['kind' => $kind, 'description' => $desc, 'per_guest' => $perGuest, 'qty' => (float) $qty, 'unit_price_cents' => BookingService::cents($in['unit_price'] ?? '', 'unit_price', true),
            'tax_bp' => ($in['tax_rate'] ?? '') === '' ? BookingService::setting('bq_tax_bp') : BookingService::taxBp($in['tax_rate'])];
    }

    public function addLine(User $by, Event $e, array $in): EventLine
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        $d = $this->lineData($in);

        return DB::transaction(function () use ($e, $d) {
            $e = $this->editable($e);
            $l = EventLine::create($d + ['event_id' => $e->id, 'sort' => (int) EventLine::where('event_id', $e->id)->max('sort') + 1]);
            $e->status === 'quoted' && $this->withdrawQuote($e);
            Audit::record('event.line_add', 'event', $e->id, null, ['line' => $l->description, 'price' => $l->unit_price_cents], null, $e->site_id);

            return $l;
        });
    }

    public function addPackage(User $by, Event $e, int $packageId, mixed $qty = 1): EventLine
    {
        $p = BqPackage::where('id', $packageId)->where('is_active', true)->first();
        if (! $p) {
            $this->fail('package_id', 'Choose a package.');
        }

        return $this->addLine($by, $e, ['kind' => $p->kind, 'description' => $p->name.($p->description ? ' – '.$p->description : ''), 'per_guest' => $p->per_guest, 'qty' => $qty, 'unit_price' => number_format($p->unit_price_cents / 100, 2, '.', ''), 'tax_rate' => $p->tax_bp / 100]);
    }

    public function updateLine(User $by, EventLine $l, array $in): EventLine
    {
        $e = Event::findOrFail($l->event_id);
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        $d = $this->lineData($in);

        return DB::transaction(function () use ($e, $l, $d) {
            $e = $this->editable($e);
            $before = $l->only(['description', 'qty', 'unit_price_cents', 'per_guest']);
            $l->update($d);
            $e->status === 'quoted' && $this->withdrawQuote($e);
            Audit::record('event.line_change', 'event', $e->id, $before, $l->only(array_keys($before)), null, $e->site_id);

            return $l;
        });
    }

    public function removeLine(User $by, EventLine $l): void
    {
        $e = Event::findOrFail($l->event_id);
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        DB::transaction(function () use ($e, $l) {
            $e = $this->editable($e);
            $l->delete();
            $e->status === 'quoted' && $this->withdrawQuote($e);
            Audit::record('event.line_remove', 'event', $e->id, ['line' => $l->description], null, null, $e->site_id);
        });
    }

    // ------------------------------------------------------------ quote, confirm, complete, cancel

    public function issueQuote(User $by, Event $e, ?int $validDays = null): EventQuote
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        $validDays ??= BookingService::setting('bq_quote_days');
        if ($validDays < 1 || $validDays > 90) {
            $this->fail('valid_days', 'A quote stays valid for 1 to 90 days.');
        }

        return DB::transaction(function () use ($by, $e, $validDays) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if (! in_array($e->status, ['enquiry', 'quoted'], true)) {
                $this->bad('A '.strtolower(self::STATUSES[$e->status]).' event cannot be quoted.');
            }
            Venue::lockForUpdate()->find($e->venue_id);
            $t = $this->workingTotals($e);
            if (! $t['lines']) {
                $this->fail('lines', 'Add at least one line before quoting.');
            }
            if ($t['total'] <= 0) {
                $this->fail('lines', 'The quotation total must be above zero.');
            }
            $this->checkVenue($e->venue_id, $e->starts_at, $e->ends_at, $e->id);
            EventQuote::where('event_id', $e->id)->where('status', 'issued')->update(['status' => 'superseded']);
            $q = EventQuote::create(['event_id' => $e->id, 'version' => (int) EventQuote::where('event_id', $e->id)->max('version') + 1, 'guests' => $this->guestsFor($e), 'lines' => $t['lines'],
                'subtotal_cents' => $t['subtotal'], 'tax_cents' => $t['tax'], 'total_cents' => $t['total'], 'valid_until' => now()->addDays($validDays)->toDateString(), 'issued_by' => $by->id]);
            $deposit = (int) round($t['total'] * BookingService::setting('bq_deposit_pct') / 100);
            $e->update(['status' => 'quoted', 'deposit_required_cents' => $deposit]);
            Audit::record('event.quote', 'event', $e->id, null, ['version' => $q->version, 'total_cents' => $q->total_cents, 'deposit_required_cents' => $deposit, 'valid_until' => $q->valid_until->toDateString()], null, $e->site_id);

            return $q;
        });
    }

    /** The customer accepts: the deposit must be in, or waived with a reason by someone who handles money. */
    public function confirm(User $by, Event $e, ?string $waiveReason = null): Event
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        $waiveReason = trim((string) $waiveReason);
        if ($waiveReason !== '') {
            BookingService::need($by, 'bookings.finance');
        }

        return DB::transaction(function () use ($by, $e, $waiveReason) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if ($e->status !== 'quoted') {
                $this->bad('Only a quoted event can be confirmed.');
            }
            $q = EventQuote::where('event_id', $e->id)->where('status', 'issued')->orderByDesc('version')->first();
            if (! $q) {
                $this->bad('There is no open quotation.');
            }
            if ($q->valid_until->lt(Carbon::today())) {
                $q->update(['status' => 'expired']);
                $this->bad('The quotation expired on '.$q->valid_until->toDateString().'. Issue a new one.', 'EXPIRED');
            }
            if ($e->starts_at->lt(now())) {
                $this->bad('The event date has passed.');
            }
            Venue::lockForUpdate()->find($e->venue_id);
            $this->checkVenue($e->venue_id, $e->starts_at, $e->ends_at, $e->id);
            $held = $this->held($e);
            if ($held < $e->deposit_required_cents && $waiveReason === '') {
                $this->bad('The deposit of '.number_format($e->deposit_required_cents / 100, 2).' is not in yet (held '.number_format($held / 100, 2).').', 'DEPOSIT_DUE');
            }
            $q->update(['status' => 'accepted', 'accepted_at' => now()]);
            $e->update(['status' => 'confirmed', 'confirmed_at' => now(), 'deposit_waived_reason' => $held < $e->deposit_required_cents ? mb_substr($waiveReason, 0, 255) : null, 'guests_guaranteed' => $e->guests_guaranteed ?: $q->guests]);
            Audit::record('event.confirm', 'event', $e->id, ['status' => 'quoted'], ['status' => 'confirmed', 'quote' => $q->version, 'held_cents' => $held], $waiveReason ?: null, $e->site_id);

            return $e;
        });
    }

    public function complete(User $by, Event $e, mixed $guestsFinal): Event
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        if (! is_numeric($guestsFinal) || (int) $guestsFinal < 1 || (int) $guestsFinal > 20000) {
            $this->fail('guests_final', 'Enter the number of guests counted on the day.');
        }

        return DB::transaction(function () use ($e, $guestsFinal) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if ($e->status !== 'confirmed') {
                $this->bad('Only a confirmed event can be completed.');
            }
            if ($e->starts_at->gt(now())) {
                $this->bad('The event has not started yet.');
            }
            $e->update(['status' => 'completed', 'guests_final' => (int) $guestsFinal]);
            Audit::record('event.complete', 'event', $e->id, ['status' => 'confirmed'], ['status' => 'completed', 'guests_final' => (int) $guestsFinal], null, $e->site_id);

            return $e;
        });
    }

    /** Cancelling with money held says what happens to it: give it back or keep it. */
    public function cancel(User $by, Event $e, string $reason, ?string $deposit = null, ?int $financialAccountId = null): Event
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason for cancelling.');
        }

        return DB::transaction(function () use ($by, $e, $reason, $deposit, $financialAccountId) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if (! in_array($e->status, ['enquiry', 'quoted', 'confirmed'], true)) {
                $this->bad('A '.strtolower(self::STATUSES[$e->status]).' event cannot be cancelled.');
            }
            $held = $this->held($e);
            if ($held > 0) {
                BookingService::need($by, 'bookings.finance');
                if (! in_array($deposit, ['refund', 'forfeit'], true)) {
                    $this->fail('deposit', number_format($held / 100, 2).' is held for this event. Choose to refund it or keep it.');
                }
                if ($deposit === 'refund') {
                    if (! $financialAccountId) {
                        $this->fail('financial_account', 'Choose the account the refund is paid from.');
                    }
                    $this->refundIn($by, $e, $held, (int) $financialAccountId, 'Event cancelled: '.trim($reason), null);
                } else {
                    EventLedger::create(['event_id' => $e->id, 'site_id' => $e->site_id, 'type' => 'forfeit', 'amount_cents' => -$held, 'reason' => mb_substr(trim($reason), 0, 255), 'user_id' => $by->id]);
                }
            }
            EventQuote::where('event_id', $e->id)->where('status', 'issued')->update(['status' => 'superseded']);
            $e->update(['status' => 'cancelled', 'cancel_reason' => mb_substr(trim($reason), 0, 255)]);
            Audit::record('event.cancel', 'event', $e->id, null, ['held_cents' => $held, 'deposit' => $held > 0 ? $deposit : null], $reason, $e->site_id);

            return $e;
        });
    }

    // ------------------------------------------------------------ money in and out

    private function financeAccount(User $by, int $id)
    {
        return app(FinanceService::class)->lockAccountFor($by, $id);
    }

    /** A deposit or payment from the customer. A repeat of the same key returns the first row. */
    public function receive(User $by, Event $e, string $kind, mixed $amount, int $financialAccountId, string $reference, ?string $key = null): EventLedger
    {
        BookingService::need($by, 'bookings.finance');
        BookingService::scope($by, $e->site_id);
        if (! in_array($kind, ['deposit', 'payment'], true)) {
            $this->fail('kind', 'Choose deposit or payment.');
        }
        $c = BookingService::cents($amount, 'amount');
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 80) {
            $this->fail('reference', 'Enter the payment reference (receipt, transfer or cheque number).');
        }
        $key = $key ? mb_substr(trim($key), 0, 64) : null;
        if ($key && ($same = EventLedger::where('source_key', 'recv:'.$key)->first())) {
            return $same;
        }

        return DB::transaction(function () use ($by, $e, $kind, $c, $financialAccountId, $reference, $key) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if (! in_array($e->status, ['quoted', 'confirmed', 'completed'], true)) {
                $this->bad('Money cannot be taken for a '.strtolower(self::STATUSES[$e->status]).' event.');
            }
            $q = $this->currentQuote($e);
            if (! $q) {
                $this->bad('Issue a quotation first.');
            }
            $cap = $this->payable($e, $q);
            if ($this->held($e) + $c > $cap) {
                $this->bad('That would be more than the '.($e->status === 'completed' ? 'invoice' : 'quotation').' total of '.number_format($cap / 100, 2).'.', 'INVALID');
            }
            $fa = $this->financeAccount($by, $financialAccountId);
            $entry = app(FinanceService::class)->postEntry($fa, $c, 'event_payment', $by, ['ref_type' => 'event', 'ref_id' => $e->id, 'reference' => $reference, 'reason' => ucfirst($kind).' for '.$e->number]);
            $row = EventLedger::create(['event_id' => $e->id, 'site_id' => $e->site_id, 'type' => $kind, 'amount_cents' => $c, 'reference' => $reference, 'account_entry_id' => $entry->id, 'source_key' => $key ? 'recv:'.$key : null, 'user_id' => $by->id]);
            Audit::record('event.'.$kind, 'event', $e->id, null, ['amount_cents' => $c, 'reference' => $reference, 'entry' => $entry->id], null, $e->site_id);

            return $row;
        });
    }

    public function refund(User $by, Event $e, mixed $amount, int $financialAccountId, string $reason, ?string $key = null): EventLedger
    {
        BookingService::need($by, 'bookings.finance');
        BookingService::scope($by, $e->site_id);
        $c = BookingService::cents($amount, 'amount');
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason for the refund.');
        }
        $key = $key ? mb_substr(trim($key), 0, 64) : null;
        if ($key && ($same = EventLedger::where('source_key', 'refund:'.$key)->first())) {
            return $same;
        }

        return DB::transaction(function () use ($by, $e, $c, $financialAccountId, $reason, $key) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if (! in_array($e->status, ['quoted', 'confirmed', 'completed'], true)) {
                $this->bad('A refund is not possible for a '.strtolower(self::STATUSES[$e->status]).' event.');
            }

            return $this->refundIn($by, $e, $c, $financialAccountId, trim($reason), $key);
        });
    }

    /** Inside the caller's transaction, with the event locked. */
    private function refundIn(User $by, Event $e, int $c, int $financialAccountId, string $reason, ?string $key): EventLedger
    {
        if ($c > $this->held($e)) {
            $this->bad('Only '.number_format($this->held($e) / 100, 2).' is held for this event.', 'BELOW_ZERO');
        }
        $fa = $this->financeAccount($by, $financialAccountId);
        $entry = app(FinanceService::class)->postEntry($fa, -$c, 'event_payment', $by, ['ref_type' => 'event', 'ref_id' => $e->id, 'reference' => $e->number, 'reason' => mb_substr($reason, 0, 255)]);
        $row = EventLedger::create(['event_id' => $e->id, 'site_id' => $e->site_id, 'type' => 'refund', 'amount_cents' => -$c, 'reason' => mb_substr($reason, 0, 255), 'account_entry_id' => $entry->id, 'source_key' => $key ? 'refund:'.$key : null, 'user_id' => $by->id]);
        Audit::record('event.refund', 'event', $e->id, null, ['amount_cents' => $c, 'entry' => $entry->id], $reason, $e->site_id);

        return $row;
    }

    /** Undo a deposit, payment or refund that was entered wrongly. Once, with a reason; the bank account moves back too. */
    public function reverse(User $by, int $ledgerId, string $reason): EventLedger
    {
        BookingService::need($by, 'bookings.finance');
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $ledgerId, $reason) {
            $orig = EventLedger::lockForUpdate()->find($ledgerId);
            if (! $orig) {
                throw new ApiError('No such entry.', 'NOT_FOUND', 404);
            }
            $e = Event::lockForUpdate()->findOrFail($orig->event_id);
            BookingService::scope($by, $e->site_id);
            if (! in_array($orig->type, ['deposit', 'payment', 'refund'], true) || EventLedger::where('reverses_id', $orig->id)->exists()) {
                $this->bad('That entry cannot be reversed (it is a reversal, was already reversed, or is not a cash movement).');
            }
            if ($e->status === 'invoiced') {
                $this->bad('The event is invoiced. Money is corrected with a refund or a credit note on the account.');
            }
            $back = -$orig->amount_cents;
            if ($this->held($e) + $back < 0) {
                $this->bad('Reversing this would leave the event with less than nothing held.', 'BELOW_ZERO');
            }
            $entry = AccountEntry::find($orig->account_entry_id);
            $fa = $this->financeAccount($by, $entry->financial_account_id);
            $new = app(FinanceService::class)->postEntry($fa, $back, 'event_payment', $by, ['ref_type' => 'event', 'ref_id' => $e->id, 'reference' => $e->number, 'reason' => 'Reversal: '.mb_substr(trim($reason), 0, 200)]);
            $row = EventLedger::create(['event_id' => $e->id, 'site_id' => $e->site_id, 'type' => 'reversal', 'amount_cents' => $back, 'reason' => mb_substr(trim($reason), 0, 255), 'account_entry_id' => $new->id, 'reverses_id' => $orig->id, 'user_id' => $by->id]);
            Audit::record('event.reversal', 'event', $e->id, ['entry' => $orig->id, 'type' => $orig->type, 'amount_cents' => $orig->amount_cents], ['amount_cents' => $back], $reason, $e->site_id);

            return $row;
        });
    }

    // ------------------------------------------------------------ the invoice

    /** One invoice, from the accepted quotation and the head count billed. The deposits are applied; any rest is paid first or charged to the customer's account. */
    public function invoice(User $by, Event $e): EventInvoice
    {
        BookingService::need($by, 'bookings.finance');
        BookingService::scope($by, $e->site_id);

        return DB::transaction(function () use ($by, $e) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            if ($e->status !== 'completed') {
                $this->bad($e->status === 'invoiced' ? 'This event is already invoiced.' : 'Only a completed event can be invoiced.');
            }
            $q = EventQuote::where('event_id', $e->id)->where('status', 'accepted')->orderByDesc('version')->first();
            if (! $q) {
                $this->bad('There is no accepted quotation.');
            }
            $guests = $this->billedGuests($e, $q);
            $t = self::totals($q->lines, $guests);
            $held = $this->held($e);
            if ($held > $t['total']) {
                $this->bad('The event holds '.number_format($held / 100, 2).', more than the invoice of '.number_format($t['total'] / 100, 2).'. Refund '.number_format(($held - $t['total']) / 100, 2).' first.', 'OVERPAID');
            }
            $due = $t['total'] - $held;
            $charged = 0;
            $number = DocumentNumbers::next('EIN', $e->site_id);
            if ($due > 0) {
                if (! $e->corporate_account_id) {
                    $this->bad('Collect the balance of '.number_format($due / 100, 2).' first, or bill the customer\'s corporate account.', 'BALANCE_DUE');
                }
                $acct = CorporateAccount::lockForUpdate()->find($e->corporate_account_id);
                $svc = app(CorporateAccountService::class);
                if (! $acct || $acct->status !== 'active' || $svc->available($acct) < $due) {
                    $this->bad('The corporate account cannot take '.number_format($due / 100, 2).' (not active or over its limit).', 'LIMIT');
                }
                CustomerLedger::create(['corporate_account_id' => $acct->id, 'type' => 'charge', 'amount_cents' => $due, 'site_id' => $e->site_id, 'business_date' => self::localToday($e->site_id), 'ref_type' => 'event', 'ref_id' => $e->id,
                    'source_key' => 'event-invoice:'.$e->id, 'reference' => $number, 'user_id' => $by->id]);
                $charged = $due;
            }
            $inv = EventInvoice::create(['number' => $number, 'event_id' => $e->id, 'site_id' => $e->site_id, 'customer_id' => $e->customer_id, 'invoice_date' => self::localToday($e->site_id), 'guests_billed' => $guests, 'lines' => $t['lines'],
                'subtotal_cents' => $t['subtotal'], 'tax_cents' => $t['tax'], 'total_cents' => $t['total'], 'deposits_applied_cents' => $held, 'charged_to_account_cents' => $charged, 'issued_by' => $by->id]);
            $held > 0 && EventLedger::create(['event_id' => $e->id, 'site_id' => $e->site_id, 'type' => 'applied', 'amount_cents' => -$held, 'reference' => $number, 'user_id' => $by->id]);
            $e->update(['status' => 'invoiced']);
            // Deposits held for the event produced no eTIMS event; the sale is reported once, here, when the invoice settles them (and any balance charged to the account).
            app(EtimsSales::class)->report('sale', 'event_invoice', $inv->id, '', $e->site_id, (int) $t['total'], $by);
            Audit::record('event.invoice', 'event', $e->id, null, ['number' => $number, 'total_cents' => $t['total'], 'applied_cents' => $held, 'charged_cents' => $charged, 'guests' => $guests], null, $e->site_id);

            return $inv;
        });
    }

    private static function localToday(int $siteId): string
    {
        return now()->setTimezone(Site::whereKey($siteId)->value('timezone') ?: config('app.timezone'))->toDateString();
    }

    public function csv($rows): string
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, ['Number', 'Site', 'Event', 'Kind', 'Venue', 'Starts (UTC)', 'Guests', 'Status', 'Deposit required', 'Held']);
        $sites = Site::pluck('code', 'id');
        $venues = Venue::pluck('name', 'id');
        foreach ($rows as $e) {
            fputcsv($f, [$e->number, $sites[$e->site_id] ?? '', BookingService::safe($e->name), $e->kind, $venues[$e->venue_id] ?? '', $e->starts_at->utc()->format('Y-m-d H:i'), $e->guests_final ?: ($e->guests_guaranteed ?: $e->guests_expected), $e->status,
                number_format($e->deposit_required_cents / 100, 2, '.', ''), number_format($this->held($e) / 100, 2, '.', '')]);
        }
        rewind($f);

        return stream_get_contents($f);
    }
}
