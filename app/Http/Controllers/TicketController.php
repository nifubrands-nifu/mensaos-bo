<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Event;
use App\Models\FinancialAccount;
use App\Models\Site;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Models\TicketType;
use App\Models\Venue;
use App\Services\BookingService;
use App\Services\TicketingService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Entrance tickets: the event's ticketing page, counter sales, printable tickets, refunds and the gate. */
class TicketController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly TicketingService $svc) {}

    private function visible(Request $r, int $siteId): void
    {
        BookingService::scope($r->user(), $siteId);
    }

    public function show(Request $r, Event $event)
    {
        $this->visible($r, $event->site_id);
        $site = Site::find($event->site_id);
        $u = $r->user();
        $ids = $u->siteIds();

        return view('banqueting.tickets', ['e' => $event, 'site' => $site, 'tz' => $site->timezone ?: config('app.timezone'), 'venue' => Venue::find($event->venue_id), 's' => $this->svc->summary($event),
            'orders' => TicketOrder::where('event_id', $event->id)->orderByDesc('id')->limit(100)->get(), 'ticketCounts' => Ticket::where('event_id', $event->id)->where('status', '!=', 'void')->selectRaw('ticket_order_id, count(*) c')->groupBy('ticket_order_id')->pluck('c', 'ticket_order_id'),
            'accounts' => FinancialAccount::where('is_active', true)->where('site_id', $event->site_id)->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderBy('name')->get(),
            'can' => $u->allows('bookings.manage'), 'fin' => $u->allows('bookings.finance'), 'methods' => TicketingService::METHODS, 'key' => (string) Str::uuid(), 'onlineMethods' => array_values(app(\App\Services\TicketPaymentService::class)->methods())]);
    }

    public function enable(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $this->svc->enable($r->user(), $event, $r->boolean('on'));

            return back()->with('ok', $r->boolean('on') ? 'Ticketing is on.' : 'Ticketing is off.');
        });
    }

    public function saveType(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $this->svc->saveType($r->user(), $event, $r->filled('id') ? TicketType::findOrFail($r->input('id')) : null, $r->all());

            return back()->with('ok', 'Ticket type saved.');
        });
    }

    public function online(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $this->svc->setOnline($r->user(), $event, $r->boolean('on'), $r->filled('online_account_id') ? (int) $r->input('online_account_id') : null);

            return back()->with('ok', $r->boolean('on') ? 'The online ticket page is on.' : 'The online ticket page is off.');
        });
    }

    public function sell(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $o = $this->svc->sell($r->user(), $event, $r->all(), $r->input('key'));

            return redirect()->route('bq.tickets.print', $o)->with('ok', $o->number.': '.number_format($o->total_cents / 100, 2).' taken.');
        });
    }

    public function refund(Request $r, TicketOrder $order)
    {
        return $this->guard(function () use ($r, $order) {
            $this->svc->refund($r->user(), $order, (string) $r->input('reason'));

            return redirect()->route('bq.tickets', $order->event_id)->with('ok', $order->number.' refunded in the books.'.($order->channel === 'online' ? ' The buyer\'s money is not sent back automatically: refund it through '.($order->provider === 'pesapal' ? 'your Pesapal dashboard' : 'M-Pesa').'.' : ''));
        });
    }

    public function print(Request $r, TicketOrder $order)
    {
        $this->visible($r, $order->site_id);
        $e = Event::findOrFail($order->event_id);
        $site = Site::find($e->site_id);

        return view('banqueting.ticket_print', ['o' => $order, 'e' => $e, 'site' => $site, 'tz' => $site->timezone ?: config('app.timezone'), 'venue' => Venue::find($e->venue_id),
            'tickets' => Ticket::where('ticket_order_id', $order->id)->orderBy('id')->get(), 'types' => TicketType::where('event_id', $e->id)->pluck('name', 'id')]);
    }

    public function gate(Request $r, Event $event)
    {
        $this->visible($r, $event->site_id);
        $site = Site::find($event->site_id);

        return view('banqueting.gate', ['e' => $event, 'tz' => $site->timezone ?: config('app.timezone'), 's' => $this->svc->summary($event), 'can' => $r->user()->allows('bookings.manage'),
            'recent' => Ticket::where('event_id', $event->id)->where('status', 'used')->orderByDesc('used_at')->limit(12)->get(), 'types' => TicketType::where('event_id', $event->id)->pluck('name', 'id')]);
    }

    public function scan(Request $r, Event $event)
    {
        try {
            $this->visible($r, $event->site_id);
            $res = $this->svc->checkIn($r->user(), $event, (string) $r->input('code'), $r->boolean('force'));
            $s = $this->svc->summary($event);

            return response()->json($res + ['admitted' => $s['admitted'], 'sold' => $s['sold']]);
        } catch (ValidationException $e) {
            return response()->json(['result' => 'error', 'message' => collect($e->errors())->flatten()->first()], 422);
        } catch (ApiError $e) {
            return response()->json(['result' => 'error', 'message' => $e->getMessage()], $e->status);
        }
    }

    public function undo(Request $r, Ticket $ticket)
    {
        return $this->guard(function () use ($r, $ticket) {
            $this->svc->undo($r->user(), $ticket);

            return back()->with('ok', 'The ticket is valid again.');
        });
    }
}
