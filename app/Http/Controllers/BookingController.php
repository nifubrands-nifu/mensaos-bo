<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\BqPackage;
use App\Models\Customer;
use App\Models\Event;
use App\Models\EventInvoice;
use App\Models\EventLedger;
use App\Models\EventLine;
use App\Models\EventQuote;
use App\Models\FinancialAccount;
use App\Models\Reservation;
use App\Models\Site;
use App\Models\Venue;
use App\Services\BookingService;
use App\Models\DepositEntry;
use App\Models\DepositRule;
use App\Models\GuestMessage;
use App\Services\DepositRuleService;
use App\Services\EventService;
use App\Services\GuestMessageService;
use App\Services\ReservationDeposits;
use App\Services\ReservationDeskService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Banqueting, reservations and events. The rules live in BookingService and EventService; this only turns forms into calls. */
class BookingController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly BookingService $book, private readonly EventService $events) {}

    private function done(string $message, callable $fn, ?string $to = null)
    {
        return $this->guard(function () use ($message, $fn, $to) {
            $fn();

            return ($to ? redirect($to) : back())->with('ok', $message);
        });
    }

    private function sites(Request $r)
    {
        $ids = $r->user()->siteIds();

        return Site::where('is_active', true)->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('code')->get();
    }

    private function visible(Request $r, int $siteId): void
    {
        abort_unless($r->user()->canSeeSite($siteId), 403);
    }

    private function csv(string $body, string $name)
    {
        return response($body, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="'.Str::slug($name).'.csv"']);
    }

    // ------------------------------------------------------------ calendar

    public function calendar(Request $r)
    {
        $view = in_array($r->input('view'), ['day', 'week', 'month'], true) ? $r->input('view') : 'week';
        try {
            $anchor = $r->filled('date') ? \Illuminate\Support\Carbon::parse((string) $r->input('date'))->startOfDay() : now()->startOfDay();
        } catch (\Throwable) {
            $anchor = now()->startOfDay();
        }
        $siteId = $r->input('site_id') ? (int) $r->input('site_id') : null;
        // 'f' marks a submitted filter form: an unticked box is not sent, so without it the reservations show by default
        $filters = ['statuses' => (array) $r->input('status', []), 'kinds' => (array) $r->input('kind', []), 'venues' => (array) $r->input('venue', []), 'reservations' => $r->has('f') ? $r->boolean('res') : true];
        [$from, $to] = match ($view) {
            'day' => [$anchor->copy(), $anchor->copy()],
            'week' => [$anchor->copy()->startOfWeek(), $anchor->copy()->endOfWeek()],
            default => [$anchor->copy()->startOfMonth()->startOfWeek(), $anchor->copy()->endOfMonth()->endOfWeek()],
        };
        $items = $this->book->schedule($r->user(), $from, $to, $siteId, $filters);
        // dots on the mini calendar: the anchor month, same filters
        $ms = $anchor->copy()->startOfMonth()->startOfWeek();
        $me = $anchor->copy()->endOfMonth()->endOfWeek();
        $busy = [];
        foreach ($view === 'month' ? $items : $this->book->schedule($r->user(), $ms, $me, $siteId, $filters) as $i) {
            $busy[$i['start']->toDateString()] = ($busy[$i['start']->toDateString()] ?? 0) + 1;
        }
        $next = collect($this->book->schedule($r->user(), now()->startOfDay(), now()->addDays(60), $siteId, ['statuses' => $filters['statuses'], 'kinds' => $filters['kinds'], 'venues' => $filters['venues'], 'reservations' => false]))->first(fn ($i) => $i['end']->isFuture());

        return view('banqueting.calendar', ['items' => $items, 'view' => $view, 'anchor' => $anchor, 'from' => $from, 'to' => $to, 'busy' => $busy, 'next' => $next, 'filters' => $filters,
            'sites' => $this->sites($r), 'siteId' => $siteId, 'venues' => Venue::where('is_active', true)->orderBy('name')->get(), 'statuses' => \App\Services\EventService::STATUSES, 'kinds' => \App\Services\EventService::KINDS]);
    }

    // ------------------------------------------------------------ reservations

    public function reservations(Request $r)
    {
        $ids = $r->user()->siteIds();
        $range = array_key_exists((string) $r->input('range'), ReservationDeskService::RANGES) ? (string) $r->input('range') : ($r->filled('from') || $r->filled('to') || $r->filled('status') ? 'custom' : 'upcoming');
        [$rf, $rt] = ReservationDeskService::bounds($range);
        $base = Reservation::when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))
            ->when($r->filled('site_id'), fn ($q) => $q->where('site_id', (int) $r->input('site_id')))
            ->when($r->filled('q'), fn ($q) => $q->where(fn ($w) => $w->where('guest_name', 'like', '%'.$r->input('q').'%')->orWhere('number', 'like', '%'.$r->input('q').'%')->orWhere('phone', 'like', '%'.$r->input('q').'%')))
            ->when($rf, fn ($q) => $q->where('starts_at', '>=', $rf)->where('starts_at', '<=', $rt))
            ->when($r->filled('from') && ! $rf, fn ($q) => $q->where('starts_at', '>=', $r->input('from').' 00:00:00'))
            ->when($r->filled('to') && ! $rf, fn ($q) => $q->where('starts_at', '<=', $r->input('to').' 23:59:59'));
        if ($range === 'upcoming' && ! $r->filled('status')) {
            $base->where('starts_at', '>=', now()->subDay());
        }
        $counts = (clone $base)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');
        $rows = (clone $base)->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->orderBy('starts_at')->limit(500)->get();
        if ($r->boolean('csv') && $r->user()->allows('bookings.manage')) {
            return $this->csv($this->book->csvReservations($rows), 'reservations');
        }

        return view('banqueting.reservations', ['rows' => $rows, 'counts' => $counts, 'range' => $range, 'today' => app(ReservationDeskService::class)->today($r->user(), $r->filled('site_id') ? (int) $r->input('site_id') : null),
            'sites' => $this->sites($r), 'venues' => Venue::where('is_active', true)->orderBy('name')->get(), 'siteMap' => Site::pluck('code', 'id'), 'tzMap' => Site::pluck('timezone', 'id'), 'venueMap' => Venue::pluck('name', 'id'),
            'can' => $r->user()->allows('bookings.manage'), 'key' => (string) Str::uuid(), 'tables' => \App\Models\VenueTable::where('is_active', true)->orderBy('label')->get(), 'openNew' => $r->boolean('new'), 'pre' => $r->only(['site_id', 'venue_id', 'table_id', 'date', 'time'])]);
    }

    public function reservationStore(Request $r)
    {
        return $this->guard(function () use ($r) {
            $in = $r->all();
            $walkIn = $r->input('type') === 'walkin';
            if ($walkIn) {
                // A guest without a booking: now, in the site's own time, and straight to the table.
                $tz = Site::whereKey((int) $r->input('site_id'))->value('timezone') ?: config('app.timezone');
                $in['date'] = now($tz)->format('Y-m-d');
                $in['time'] = now($tz)->format('H:i');
                $in['guest_name'] = trim((string) ($in['guest_name'] ?? '')) !== '' ? $in['guest_name'] : 'Walk-in';
                $in['notes'] = trim('Walk-in. '.($in['notes'] ?? ''));
            }
            $res = $this->book->create($r->user(), $in);
            if ($r->filled('table_id')) {
                $res = app(\App\Services\FloorPlanService::class)->assign($r->user(), $res, (int) $r->input('table_id'), $r->boolean('force'));
            }
            if ($walkIn && $res->status === 'confirmed') {
                $res = $this->book->move($r->user(), $res, 'seated', null, $r->input('table_label'));
            }

            return redirect()->route('bq.reservation', $res)->with('ok', $res->number.' is '.strtolower(BookingService::STATUSES[$res->status]).'.');
        });
    }

    // ------------------------------------------------------------ desk views

    private function deskSite(Request $r): ?Site
    {
        $sites = $this->sites($r);

        return $sites->firstWhere('id', (int) $r->input('site_id')) ?? $sites->first();
    }

    public function timeline(Request $r)
    {
        $site = $this->deskSite($r);
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('date')) ? $r->input('date') : now($site?->timezone ?: config('app.timezone'))->format('Y-m-d');

        return view('banqueting.timeline', ['site' => $site, 'sites' => $this->sites($r), 'date' => $date, 't' => $site ? app(ReservationDeskService::class)->timeline($r->user(), $site, $date) : null, 'can' => $r->user()->allows('bookings.manage')]);
    }

    public function analytics(Request $r)
    {
        $range = array_key_exists((string) $r->input('range'), ReservationDeskService::RANGES) && $r->input('range') !== 'upcoming' ? $r->input('range') : 'month';
        [$from, $to] = ReservationDeskService::bounds($range);
        $siteId = $r->filled('site_id') ? (int) $r->input('site_id') : null;

        return view('banqueting.analytics', ['a' => app(ReservationDeskService::class)->analytics($r->user(), $from, $to, $siteId), 'range' => $range, 'sites' => $this->sites($r), 'siteId' => $siteId, 'from' => $from, 'to' => $to]);
    }

    public function activity(Request $r)
    {
        $siteId = $r->filled('site_id') ? (int) $r->input('site_id') : null;
        $rows = app(ReservationDeskService::class)->activity($r->user(), $siteId);

        return view('banqueting.activity', ['rows' => $rows, 'sites' => $this->sites($r), 'siteId' => $siteId, 'resMap' => Reservation::whereIn('id', $rows->pluck('entity_id')->filter()->all())->pluck('number', 'id')]);
    }

    public function reservation(Request $r, Reservation $reservation)
    {
        $this->visible($r, $reservation->site_id);
        $site = Site::find($reservation->site_id);

        return view('banqueting.reservation', ['r' => $reservation, 'site' => $site, 'tz' => $site->timezone ?: config('app.timezone'), 'venues' => Venue::where('site_id', $site->id)->where('is_active', true)->orderBy('name')->get(), 'can' => $r->user()->allows('bookings.manage'),
            'customer' => $reservation->customer_id ? Customer::find($reservation->customer_id) : null, 'next' => BookingService::TRANSITIONS[$reservation->status] ?? [],
            'tables' => $reservation->venue_id ? \App\Models\VenueTable::where('venue_id', $reservation->venue_id)->where('is_active', true)->orderBy('label')->get() : collect(), 'ledger' => DepositEntry::where('reservation_id', $reservation->id)->orderBy('id')->get(), 'held' => ReservationDeposits::held($reservation), 'canMoney' => $r->user()->allows('bookings.finance'),
            'messages' => GuestMessage::where('reservation_id', $reservation->id)->orderByDesc('id')->limit(30)->get()]);
    }

    /** The inbox: reservation requests waiting for a yes or no, as cards, and what was decided lately. */
    public function requests(Request $r)
    {
        $ids = $r->user()->siteIds();
        $scope = fn () => Reservation::when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($r->filled('site_id'), fn ($q) => $q->where('site_id', (int) $r->input('site_id')));
        $waiting = $scope()->where('status', 'requested')->where('starts_at', '>=', now()->subDay())->orderBy('starts_at')->limit(200)->get();
        $recent = $scope()->whereIn('status', ['confirmed', 'cancelled'])->where('source', 'online')->where('updated_at', '>=', now()->subDays(3))->orderByDesc('updated_at')->limit(15)->get();

        return view('banqueting.requests', ['waiting' => $waiting, 'recent' => $recent, 'sites' => $this->sites($r), 'siteMap' => Site::pluck('code', 'id'), 'tzMap' => Site::pluck('timezone', 'id'), 'currencyMap' => Site::pluck('currency', 'id'),
            'venueMap' => Venue::pluck('name', 'id'), 'can' => $r->user()->allows('bookings.manage')]);
    }

    public function reservationUpdate(Request $r, Reservation $reservation)
    {
        return $this->done('Saved.', fn () => $this->book->update($r->user(), $reservation, $r->all()));
    }

    public function reservationMove(Request $r, Reservation $reservation)
    {
        return $this->done('Updated.', function () use ($r, $reservation) {
            if ($r->input('to') === 'seated' && $r->filled('table_id')) {
                app(\App\Services\FloorPlanService::class)->assign($r->user(), $reservation, (int) $r->input('table_id'), $r->boolean('force'));
            }

            return $this->book->move($r->user(), $reservation, (string) $r->input('to'), $r->input('reason'), $r->input('table'));
        });
    }

    // ------------------------------------------------------------ events

    public function eventIndex(Request $r)
    {
        $ids = $r->user()->siteIds();
        $dr = \App\Support\DateRange::parse($r->all());
        $rows = Event::when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))
            ->when($r->filled('site_id'), fn ($q) => $q->where('site_id', (int) $r->input('site_id')))
            ->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))
            ->when($r->filled('q'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$r->input('q').'%')->orWhere('number', 'like', '%'.$r->input('q').'%')))
            ->tap(fn ($q) => $dr->apply($q, 'starts_at'))->orderByDesc('starts_at')->limit(500)->get();
        if ($r->boolean('csv') && $r->user()->allows('bookings.manage')) {
            return $this->csv($this->events->csv($rows), 'events');
        }

        return view('banqueting.events', ['dr' => $dr, 'rows' => $rows, 'sites' => $this->sites($r), 'siteMap' => Site::pluck('code', 'id'), 'venueMap' => Venue::pluck('name', 'id'), 'names' => Customer::whereIn('id', $rows->pluck('customer_id'))->pluck('display_name', 'id'), 'svc' => $this->events, 'can' => $r->user()->allows('bookings.manage')]);
    }

    public function eventNew(Request $r)
    {
        return view('banqueting.event_form', ['e' => null, 'sites' => $this->sites($r), 'venues' => Venue::where('is_active', true)->orderBy('name')->get(), 'key' => (string) Str::uuid(), 'tz' => null]);
    }

    /** The simple form for an event the site hosts itself and sells tickets for. */
    public function ticketedNew(Request $r)
    {
        return view('banqueting.ticketed_form', ['sites' => $this->sites($r), 'venues' => Venue::where('is_active', true)->orderBy('name')->get(), 'key' => (string) Str::uuid()]);
    }

    public function ticketedStore(Request $r)
    {
        return $this->guard(function () use ($r) {
            $e = $this->events->createTicketed($r->user(), $r->all());

            return redirect()->route('bq.tickets', $e)->with('ok', $e->number.' is ready. Add ticket types and prices below (an entrance fee, a voucher, or a special package).');
        });
    }

    public function eventStore(Request $r)
    {
        return $this->guard(function () use ($r) {
            $e = $this->events->create($r->user(), $r->all());

            return redirect()->route('bq.event', $e)->with('ok', $e->number.' created. Add lines, then issue a quotation.');
        });
    }

    public function eventEdit(Request $r, Event $event)
    {
        $this->visible($r, $event->site_id);
        $site = Site::find($event->site_id);

        return view('banqueting.event_form', ['e' => $event, 'sites' => $this->sites($r), 'venues' => Venue::where('site_id', $event->site_id)->where('is_active', true)->orderBy('name')->get(), 'key' => null, 'tz' => $site->timezone ?: config('app.timezone'), 'customer' => Customer::find($event->customer_id)]);
    }

    public function eventUpdate(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $this->events->update($r->user(), $event, $r->all());

            return redirect()->route('bq.event', $event)->with('ok', 'Saved.');
        });
    }

    public function eventShow(Request $r, Event $event)
    {
        $this->visible($r, $event->site_id);
        $site = Site::find($event->site_id);
        $svc = $this->events;

        return view('banqueting.event', [
            'e' => $event, 'site' => $site, 'tz' => $site->timezone ?: config('app.timezone'), 'venue' => Venue::find($event->venue_id), 'customer' => Customer::find($event->customer_id),
            'venues' => Venue::where('site_id', $event->site_id)->where('is_active', true)->orderBy('name')->get(),
            'lines' => EventLine::where('event_id', $event->id)->orderBy('sort')->orderBy('id')->get(), 'totals' => $svc->workingTotals($event), 'quotes' => EventQuote::where('event_id', $event->id)->orderByDesc('version')->get(), 'quote' => $svc->currentQuote($event),
            'ledger' => EventLedger::where('event_id', $event->id)->orderBy('id')->get(), 'held' => $svc->held($event), 'invoice' => EventInvoice::where('event_id', $event->id)->first(), 'packages' => BqPackage::where('is_active', true)->orderBy('name')->get(),
            'accounts' => FinancialAccount::where('is_active', true)->when($r->user()->siteIds() !== null, fn ($q) => $q->whereIn('site_id', $r->user()->siteIds()))->orderBy('name')->get(),
            'can' => $r->user()->allows('bookings.manage'), 'fin' => $r->user()->allows('bookings.finance'), 'defaultTax' => BookingService::setting('bq_tax_bp') / 100,
            'sales' => \App\Models\Sale::where('event_id', $event->id)->where('status', 'closed')->selectRaw('count(*) n, coalesce(sum(total_cents),0) total')->first(),
        ]);
    }

    public function line(Request $r, Event $event)
    {
        return $this->done('Line added.', fn () => $r->filled('package_id') ? $this->events->addPackage($r->user(), $event, (int) $r->input('package_id'), $r->input('qty', 1)) : $this->events->addLine($r->user(), $event, $r->all()));
    }

    public function lineUpdate(Request $r, EventLine $line)
    {
        return $this->done('Line changed.', fn () => $this->events->updateLine($r->user(), $line, $r->all()));
    }

    public function lineDelete(Request $r, EventLine $line)
    {
        return $this->done('Line removed.', fn () => $this->events->removeLine($r->user(), $line));
    }

    public function quote(Request $r, Event $event)
    {
        return $this->done('Quotation issued. The venue is held.', fn () => $this->events->issueQuote($r->user(), $event, $r->filled('valid_days') ? (int) $r->input('valid_days') : null));
    }

    public function confirm(Request $r, Event $event)
    {
        return $this->done('Event confirmed.', fn () => $this->events->confirm($r->user(), $event, $r->input('waive_reason')));
    }

    public function complete(Request $r, Event $event)
    {
        return $this->done('Event completed.', fn () => $this->events->complete($r->user(), $event, $r->input('guests_final')));
    }

    public function cancel(Request $r, Event $event)
    {
        return $this->done('Event cancelled.', fn () => $this->events->cancel($r->user(), $event, (string) $r->input('reason'), $r->input('deposit'), $r->filled('financial_account_id') ? (int) $r->input('financial_account_id') : null));
    }

    public function reschedule(Request $r, Event $event)
    {
        return $this->done('Event moved.', fn () => $this->events->reschedule($r->user(), $event, $r->all(), (string) $r->input('reason')));
    }

    public function amend(Request $r, Event $event)
    {
        return $this->done('Event amended.', fn () => $this->events->amend($r->user(), $event, $r->all()));
    }

    public function receive(Request $r, Event $event)
    {
        return $this->done('Money recorded.', fn () => $this->events->receive($r->user(), $event, (string) $r->input('kind'), $r->input('amount'), (int) $r->input('financial_account_id'), (string) $r->input('reference'), $r->input('key')));
    }

    public function refund(Request $r, Event $event)
    {
        return $this->done('Refund recorded.', fn () => $this->events->refund($r->user(), $event, $r->input('amount'), (int) $r->input('financial_account_id'), (string) $r->input('reason'), $r->input('key')));
    }

    public function reverse(Request $r, EventLedger $ledger)
    {
        return $this->done('Reversed.', fn () => $this->events->reverse($r->user(), $ledger->id, (string) $r->input('reason')));
    }

    public function invoice(Request $r, Event $event)
    {
        return $this->done('Invoice issued.', fn () => $this->events->invoice($r->user(), $event));
    }

    public function invoiceShow(Request $r, Event $event)
    {
        $this->visible($r, $event->site_id);
        $inv = EventInvoice::where('event_id', $event->id)->firstOrFail();

        return view('banqueting.invoice', ['inv' => $inv, 'e' => $event, 'customer' => Customer::find($event->customer_id), 'site' => Site::find($event->site_id), 'venue' => Venue::find($event->venue_id)]);
    }

    // ------------------------------------------------------------ setup

    public function setup(Request $r)
    {
        return view('banqueting.setup', ['venues' => Venue::orderBy('site_id')->orderBy('name')->get(), 'packages' => BqPackage::orderBy('name')->get(), 'sites' => $this->sites($r), 'siteMap' => Site::pluck('code', 'id'),
            'can' => $r->user()->allows('bookings.setup'), 'cfg' => collect(array_keys(BookingService::DEFAULTS))->mapWithKeys(fn ($k) => [$k => BookingService::setting($k)])->all()]);
    }

    public function online(Request $r)
    {
        $sites = $this->sites($r);
        $site = $sites->firstWhere('id', (int) $r->query('site')) ?? $sites->first();

        $site && \App\Services\FloorMirror::ensure($site);
        $areas = $site ? Venue::where('site_id', $site->id)->where('is_active', true)->orderBy('name')->get()->each(function ($v) {
            $v->tables = \App\Models\VenueTable::where('venue_id', $v->id)->where('is_active', true)->orderBy('label')->get(['id', 'label', 'seats', 'shape', 'x', 'y']);
        }) : collect();

        return view('banqueting.online', ['areas' => $areas, 'sites' => $sites, 'site' => $site, 's' => $site ? \App\Services\OnlineBookingService::settings($site) : null, 'can' => $r->user()->allows('bookings.setup')]);
    }

    public function onlineSave(Request $r)
    {
        $site = Site::findOrFail((int) $r->input('site_id'));

        return $this->done('Online booking saved.', fn () => app(\App\Services\OnlineBookingService::class)->saveSettings($r->user(), $site, $r->all() + ['closed_weekdays' => [], 'enabled' => $r->boolean('enabled'), 'auto_confirm' => $r->boolean('auto_confirm')]));
    }

    /** Which areas of the floor plan guests may book online. The areas and their layout come from the POS floor plan. */
    public function onlineAreas(Request $r)
    {
        $site = Site::findOrFail((int) $r->input('site_id'));

        return $this->done('Areas offered online saved.', function () use ($r, $site) {
            \App\Services\BookingService::need($r->user(), 'bookings.setup');
            \App\Services\BookingService::scope($r->user(), $site->id);
            $on = array_map('intval', (array) $r->input('areas', []));
            foreach (Venue::where('site_id', $site->id)->get() as $v) {
                $want = in_array($v->id, $on, true);
                if ($v->online_bookable !== $want) {
                    $v->update(['online_bookable' => $want]);
                    \App\Services\Audit::record('venue.online', 'venue', $v->id, ['online_bookable' => ! $want], ['online_bookable' => $want], null, $site->id);
                }
            }
        });
    }

    /** Which tables are kept off the online plan, and the deposits that make a VIP section or table reservable. */
    public function onlineRules(Request $r)
    {
        $site = Site::findOrFail((int) $r->input('site_id'));

        return $this->done('Table rules saved.', function () use ($r, $site) {
            \App\Services\BookingService::need($r->user(), 'bookings.setup');
            \App\Services\BookingService::scope($r->user(), $site->id);
            $money = fn ($v, $f) => trim((string) $v) === '' ? 0 : \App\Services\BookingService::cents($v, $f, true);
            $online = array_map('intval', (array) $r->input('table_online', []));
            foreach (Venue::where('site_id', $site->id)->get() as $v) {
                $v->update(['deposit_cents' => $money($r->input('venue_deposit.'.$v->id), 'venue_deposit')]);
                foreach (\App\Models\VenueTable::where('venue_id', $v->id)->get() as $t) {
                    $t->update(['online_bookable' => in_array($t->id, $online, true), 'deposit_cents' => $money($r->input('table_deposit.'.$t->id), 'table_deposit')]);
                }
            }
            \App\Services\Audit::record('venue.online_rules', 'site', $site->id, null, ['blocked' => \App\Models\VenueTable::whereIn('venue_id', Venue::where('site_id', $site->id)->pluck('id'))->where('online_bookable', false)->count()], null, $site->id);
        });
    }

    public function designSave(Request $r)
    {
        $site = Site::findOrFail((int) $r->input('site_id'));
        $in = $r->validate(['design.accent' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'design.color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'design.mode' => ['nullable', 'in:'.implode(',', array_keys(\App\Services\GuestBrandService::MODES))],
            'design.font' => ['nullable', 'in:'.implode(',', array_keys(\App\Services\GuestBrandService::FONTS))], 'design.radius' => ['nullable', 'in:'.implode(',', array_keys(\App\Services\GuestBrandService::RADII))]]);

        return $this->done('Booking page look saved.', fn () => app(\App\Services\GuestBrandService::class)->saveSite($r->user(), $site, (array) $r->input('design', [])));
    }

    public function brandUpload(Request $r)
    {
        $site = Site::findOrFail((int) $r->input('site_id'));
        $r->validate(['image' => ['required', 'file', 'max:8192'], 'role' => ['required', 'in:'.implode(',', \App\Services\GuestBrandService::ROLES)], 'caption' => ['nullable', 'string', 'max:120']]);

        return $this->done('Picture added.', fn () => app(\App\Services\GuestBrandService::class)->upload($r->user(), 'site', $site->id, $site->id, (string) $r->input('role'), $r->file('image'), $r->input('caption')));
    }

    public function brandRemove(Request $r, int $image)
    {
        $site = Site::findOrFail((int) $r->input('site_id'));

        return $this->done('Picture removed.', fn () => app(\App\Services\GuestBrandService::class)->remove($r->user(), 'site', $site->id, $site->id, $image));
    }

    public function venueSave(Request $r)
    {
        return $this->done('Venue saved.', fn () => $this->book->saveVenue($r->user(), $r->filled('id') ? Venue::findOrFail((int) $r->input('id')) : null, $r->all() + ['online_bookable' => $r->boolean('online_bookable'), 'is_active' => $r->boolean('is_active')]));
    }

    public function packageSave(Request $r)
    {
        return $this->done('Package saved.', fn () => $this->book->savePackage($r->user(), $r->filled('id') ? BqPackage::findOrFail((int) $r->input('id')) : null, $r->all() + ['is_active' => $r->boolean('is_active')]));
    }

    public function settingsSave(Request $r)
    {
        return $this->done('Settings saved.', fn () => $this->book->saveSettings($r->user(), $r->all()));
    }

    // ------------------------------------------------------------ deposits and guest messages

    public function deposits(Request $r)
    {
        $sites = $this->sites($r);
        $site = $sites->firstWhere('id', (int) $r->query('site')) ?? $sites->first();
        $rules = $site ? DepositRule::where('site_id', $site->id)->orderByDesc('priority')->orderBy('id')->get() : collect();

        return view('banqueting.deposits', ['sites' => $sites, 'site' => $site, 'rules' => $rules, 'venues' => $site ? Venue::where('site_id', $site->id)->where('is_active', true)->orderBy('name')->get() : collect(),
            'edit' => $site && $r->query('rule') ? $rules->firstWhere('id', (int) $r->query('rule')) : null, 'can' => $r->user()->allows('bookings.setup')]);
    }

    public function depositRuleSave(Request $r)
    {
        $site = Site::findOrFail((int) $r->input('site_id'));
        $rule = $r->filled('id') ? DepositRule::where('site_id', $site->id)->findOrFail((int) $r->input('id')) : null;

        return $this->done('Deposit rule saved.', fn () => app(DepositRuleService::class)->save($r->user(), $site, $rule, $r->all() + ['is_active' => $r->boolean('is_active'), 'weekdays' => []]), route('bq.deposits', ['site' => $site->id]));
    }

    public function depositRuleDelete(Request $r, DepositRule $rule)
    {
        $this->visible($r, $rule->site_id);

        return $this->done('Deposit rule removed.', fn () => app(DepositRuleService::class)->delete($r->user(), $rule), route('bq.deposits', ['site' => $rule->site_id]));
    }

    public function depositAct(Request $r, Reservation $reservation, string $action)
    {
        $this->visible($r, $reservation->site_id);
        $svc = app(ReservationDeposits::class);
        $money = fn (string $k) => $r->filled($k) ? \App\Services\BookingService::cents($r->input($k), $k) : null;

        return $this->done('Deposit updated.', function () use ($r, $reservation, $action, $svc, $money) {
            match ($action) {
                'receive' => $svc->receive($r->user(), $reservation, $money('amount') ?? 0, (string) $r->input('method'), $r->input('reference'), (string) $r->input('request_key')),
                'refund' => $svc->refund($r->user(), $reservation, $money('amount'), (string) $r->input('method'), $r->input('reference'), (string) $r->input('reason'), (string) $r->input('request_key')),
                'forfeit' => $svc->forfeit($r->user(), $reservation, (string) $r->input('reason')),
                'waive' => $svc->waive($r->user(), $reservation, (string) $r->input('reason')),
            };
        });
    }

    public function messageSend(Request $r, Reservation $reservation)
    {
        $this->visible($r, $reservation->site_id);
        abort_unless($r->user()->allows('bookings.manage'), 403);
        $kind = (string) $r->input('kind', 'confirmation');
        $channels = array_values(array_intersect((array) $r->input('channels', []), array_keys(GuestMessageService::CHANNELS)));

        return $this->done('Queued: it goes out within a minute.', function () use ($reservation, $kind, $channels, $r) {
            if (! isset(GuestMessageService::KINDS[$kind]) || ! $channels) {
                \App\Services\BookingService::fail('channels', 'Choose a message and at least one channel.');
            }
            $n = app(GuestMessageService::class)->queue($reservation, $kind, $channels, 'm'.now()->format('His').$r->user()->id);
            if ($n === 0) {
                \App\Services\BookingService::fail('channels', 'Nothing was queued: the channel is off for this site, or the guest has no usable '.implode('/', $channels).' contact.');
            }
        });
    }

    public function messages(Request $r)
    {
        $ids = $r->user()->siteIds();
        $q = GuestMessage::query()->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($r->query('status'), fn ($q, $v) => $q->where('status', (string) $v))
            ->when($r->query('channel'), fn ($q, $v) => $q->where('channel', (string) $v))->orderByDesc('id');

        return view('banqueting.messages', ['rows' => $q->paginate(50)->withQueryString(), 'sites' => Site::pluck('code', 'id'), 'can' => $r->user()->allows('bookings.manage')]);
    }

    public function messageResend(Request $r, GuestMessage $message)
    {
        $this->visible($r, $message->site_id);
        abort_unless($r->user()->allows('bookings.manage'), 403);

        return $this->done('Sent again.', fn () => app(GuestMessageService::class)->deliver($message, true));
    }
}
