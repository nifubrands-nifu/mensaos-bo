<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Site;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Models\TicketType;
use App\Models\Venue;
use App\Services\TicketingService;
use App\Services\TicketPaymentService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The buyer-facing ticket pages. No sign-in: protection is rate limits, a honeypot, validation, the stock hold, and a secret link for each order. */
class PublicTicketController extends Controller
{
    public function __construct(private readonly TicketPaymentService $pay, private readonly TicketingService $tickets) {}

    private function site(string $code): Site
    {
        return Site::where('code', strtoupper($code))->where('is_active', true)->firstOrFail();
    }

    private function event(Site $site, int $id): Event
    {
        return Event::where('id', $id)->where('site_id', $site->id)->where('online_sales', true)->where('is_ticketed', true)->firstOrFail();
    }

    private function order(Site $site, string $token): TicketOrder
    {
        return TicketOrder::where('site_id', $site->id)->where('channel', 'online')->where('public_token', $token)->firstOrFail();
    }

    public function form(string $code, int $event)
    {
        $site = $this->site($code);
        $e = $this->event($site, $event);
        $this->tickets->releaseExpired($e->id);
        $types = TicketType::where('event_id', $e->id)->where('is_active', true)->orderBy('price_cents')->orderBy('id')->get()->map(function (TicketType $t) {
            $t->left = max(0, $t->capacity - $this->tickets->sold($t));
            $all = $this->tickets->eventLeft(Event::find($t->event_id));
            $all === null || $t->left = min($t->left, $all);
            $t->items = \App\Models\TicketPackageItem::where('ticket_type_id', $t->id)->orderBy('sort')->get();
            $t->on_sale = (! $t->sales_start || $t->sales_start->lte(now())) && (! $t->sales_end || $t->sales_end->gte(now()));

            return $t;
        });

        return view('public.tickets', ['site' => $site, 'e' => $e, 'tz' => $site->timezone ?: 'UTC', 'venue' => Venue::find($e->venue_id), 'types' => $types, 'open' => $this->pay->open($e), 'methods' => $this->pay->methods(),
            'key' => (string) Str::uuid(), 'currency' => $site->currency ?: 'KES']);
    }

    public function start(Request $r, string $code, int $event)
    {
        $site = $this->site($code);
        $e = $this->event($site, $event);
        if (filled($r->input('website'))) {                                   // honeypot: people never see this field
            return redirect()->route('tk.form', [$code, $event]);
        }
        try {
            $out = $this->pay->place($site, $e, $r->only(['qty', 'buyer_name', 'email', 'phone', 'method', 'key']), fn (TicketOrder $o) => route('tk.order', [$site->code, $o->public_token]));
        } catch (ValidationException $x) {
            return back()->withInput()->withErrors(['form' => collect($x->errors())->flatten()->first()]);
        } catch (ApiError $x) {
            return back()->withInput()->withErrors(['form' => $x->getMessage()]);
        }

        return $out['next'] === 'redirect' ? redirect()->away($out['url']) : redirect()->route('tk.order', [$site->code, $out['order']->public_token]);
    }

    public function show(Request $r, string $code, string $token)
    {
        $site = $this->site($code);
        $o = $this->pay->refresh($this->order($site, $token));
        $e = Event::findOrFail($o->event_id);

        return view('public.ticket_order', ['site' => $site, 'o' => $o, 'e' => $e, 'tz' => $site->timezone ?: 'UTC', 'venue' => Venue::find($e->venue_id), 'currency' => $site->currency ?: 'KES',
            'tickets' => in_array($o->status, ['paid', 'refunded'], true) ? Ticket::where('ticket_order_id', $o->id)->orderBy('id')->get() : collect(), 'types' => TicketType::where('event_id', $e->id)->pluck('name', 'id')]);
    }

    public function state(string $code, string $token)
    {
        $o = $this->pay->refresh($this->order($this->site($code), $token));

        return response()->json(['status' => $o->status, 'failure' => $o->status === 'pending' ? null : $o->failure])->header('Cache-Control', 'no-store');
    }

    /** The PDF tickets of a paid order, for the buyer's secret link (this is what WhatsApp fetches). */
    public function pdf(string $code, string $token)
    {
        $site = $this->site($code);
        $o = TicketOrder::where('site_id', $site->id)->where('public_token', $token)->where('status', 'paid')->firstOrFail();

        return response(app(\App\Services\TicketDelivery::class)->pdf($o), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="Tickets-'.$o->number.'.pdf"', 'Cache-Control' => 'private, max-age=0']);
    }
}
