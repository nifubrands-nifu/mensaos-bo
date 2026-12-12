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
            'costing' => collect($this->svc->summary($event)['types'])->mapWithKeys(fn ($row) => [$row['type']->id => $row['type']->is_package ? $this->svc->packageCosting($row['type']) : null])->all(), 'packageText' => collect($this->svc->summary($event)['types'])->mapWithKeys(fn ($row) => [$row['type']->id => $this->svc->packageText($row['type'])])->all(), 'eventLeft' => $this->svc->eventLeft($event), 'eventCap' => $this->svc->eventCap($event),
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

    public function settings(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $this->svc->saveSettings($r->user(), $event, $r->all());

            return back()->with('ok', 'Ticket settings saved.');
        });
    }

    /** This event's ticket: its design, its own words and its own picture. */
    public function look(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $this->visible($r, $event->site_id);
            BookingService::need($r->user(), 'bookings.setup');
            $d = app(\App\Services\TicketDesign::class);
            $tid = $r->filled('ticket_template_id') ? (int) $r->input('ticket_template_id') : null;
            if ($tid && ! \App\Models\TicketTemplate::where('id', $tid)->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $event->site_id))->exists()) {
                throw new ApiError('That design is not available for this site.', 'INVALID', 422);
            }
            $event->update(['ticket_template_id' => $tid, 'ticket_tagline' => mb_substr(trim((string) $r->input('ticket_tagline')), 0, 160) ?: null]);
            if ($r->boolean('remove_feature')) {
                $d->removeImage($r->user(), 'event', $event->id, 'feature');
            }
            if ($r->hasFile('feature')) {
                $d->putImage($r->user(), 'event', $event->id, 'feature', $r->file('feature'));
            }

            return back()->with('ok', 'The ticket look is saved.');
        });
    }

    /** Send the PDF tickets to the buyer's WhatsApp again. */
    public function resend(Request $r, TicketOrder $order)
    {
        return $this->guard(function () use ($r, $order) {
            BookingService::need($r->user(), 'bookings.manage');
            $this->visible($r, $order->site_id);
            if ($order->status !== 'paid') {
                throw new ApiError('Only a paid order can be sent.', 'BAD_STATE', 409);
            }
            if (($phone = trim((string) $r->input('phone'))) !== '') {
                if (! preg_match('/^[0-9+() \-]{5,40}$/', $phone)) {
                    BookingService::fail('phone', 'Enter a phone number.');
                }
                $order->update(['phone' => $phone]);
            }
            app(\App\Services\TicketDelivery::class)->send($order->refresh(), true);

            return back()->with('ok', $order->wa_status === 'queued' ? 'The tickets are on their way over WhatsApp.' : 'There is no phone number on this order.');
        });
    }

    /** The PDF tickets of an order, for staff to download or print. */
    public function pdf(Request $r, TicketOrder $order)
    {
        BookingService::need($r->user(), 'bookings.view');
        $this->visible($r, $order->site_id);

        return response(app(\App\Services\TicketDelivery::class)->pdf($order), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="Tickets-'.$order->number.'.pdf"']);
    }

    public function online(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $this->svc->setOnline($r->user(), $event, $r->boolean('on'), $r->filled('online_account_id') ? (int) $r->input('online_account_id') : null);

            return back()->with('ok', $r->boolean('on') ? 'The online ticket page is on.' : 'The online ticket page is off.');
        });
    }

    public function listing(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $r->validate(['public_summary' => ['nullable', 'string', 'max:300'], 'cover' => ['nullable', 'file', 'max:8192']]);
            $this->svc->setListing($r->user(), $event, $r->boolean('is_public'), $r->input('public_summary'));
            if ($r->hasFile('cover')) {
                $this->svc->setCover($r->user(), $event, (string) @file_get_contents($r->file('cover')->getRealPath()));
            }
            if ($r->boolean('remove_cover')) {
                $this->svc->removeCover($r->user(), $event);
            }

            return back()->with('ok', $r->boolean('is_public') ? 'The event is on the public events page.' : 'The event is not on the public events page.');
        });
    }

    /** One click for a site that has no account yet: makes a cash account for this event's site so ticket money has somewhere to go. */
    public function makeAccount(Request $r, Event $event)
    {
        return $this->guard(function () use ($r, $event) {
            $site = Site::findOrFail($event->site_id);
            $name = $site->name.' ticket sales';
            if (FinancialAccount::where('name', $name)->exists()) {
                $name .= ' ('.$site->code.')';
            }
            $a = app(\App\Services\FinanceService::class)->saveAccount($r->user(), null, ['name' => $name, 'kind' => 'cash', 'currency' => $site->currency ?: 'KES', 'site_id' => $site->id]);

            return back()->with('ok', 'Account "'.$a->name.'" made. Choose it below.');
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

    /** The install file that turns the gate page into an app on a phone. */
    public function gateManifest(Request $r, Event $event)
    {
        $this->visible($r, $event->site_id);
        $start = route('bq.gate', $event, false);

        return response()->json(['name' => 'Check-in: '.$event->name, 'short_name' => 'Check-in', 'start_url' => $start, 'scope' => dirname($start).'/', 'display' => 'standalone', 'orientation' => 'portrait',
            'background_color' => '#ffffff', 'theme_color' => '#21594d', 'icons' => [['src' => asset('brand/icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png'], ['src' => asset('brand/icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable']]],
            200, ['Content-Type' => 'application/manifest+json']);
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
