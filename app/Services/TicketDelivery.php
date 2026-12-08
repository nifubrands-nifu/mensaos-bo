<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Site;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Models\TicketPackageItem;
use App\Models\TicketType;
use App\Models\Venue;
use App\Services\Messaging\Messenger;
use App\Support\TicketPdf;
use Throwable;

/**
 * Gets a paid order's tickets to the buyer: a PDF ticket per guest, sent over WhatsApp as a document (with a plain link as the fallback),
 * and the same link by email for online orders. The PDF is opened by the buyer's secret link; nothing here can fail a sale.
 */
class TicketDelivery
{
    /** The PDF of every live ticket of the order, in one file. */
    public function pdf(TicketOrder $o): string
    {
        $e = Event::findOrFail($o->event_id);
        $site = Site::find($o->site_id);
        $tz = $site?->timezone ?: config('app.timezone');
        $venue = Venue::find($e->venue_id);
        $types = TicketType::where('event_id', $e->id)->get()->keyBy('id');
        $rows = [];
        $design = app(TicketDesign::class)->forEvent($e);
        foreach (Ticket::where('ticket_order_id', $o->id)->whereIn('status', ['valid', 'used'])->orderBy('id')->get() as $t) {
            $type = $types->get($t->ticket_type_id);
            $lines = $type && $type->is_package ? TicketPackageItem::where('ticket_type_id', $type->id)->orderBy('sort')->get()->map(fn ($i) => $i->qty.' x '.$i->name)->all() : [];
            $voucher = $t->voucher_cents > 0;
            $rows[] = ['site' => $site?->name ?? '', 'event' => $e->name,
                'when' => $e->starts_at->copy()->setTimezone($tz)->format('D j M Y, H:i'), 'where' => trim(($venue?->name ?? '').($site ? ' - '.$site->name : ''), ' -'),
                'holder' => (string) $t->holder_name, 'type' => $type?->name ?? 'Ticket',
                'kind' => $voucher ? 'Voucher' : ($type && $type->is_package ? 'Package' : 'Entry'),
                'note' => $voucher ? 'Worth '.number_format($t->voucher_cents / 100, 2).' off your bill on the night' : '',
                'code' => $t->code, 'lines' => $lines, 'order' => $o->number, 'design' => $design, 'tagline' => $design['tagline']];
        }

        return TicketPdf::make($rows ?: [['site' => '', 'event' => $e->name, 'when' => '', 'where' => '', 'holder' => '', 'type' => 'No valid tickets', 'kind' => '', 'note' => '', 'code' => '0', 'lines' => [], 'order' => $o->number]]);
    }

    /** The buyer's link to the PDF. Needs the order's token (set for every order made after this feature; older counter orders get one now). */
    public function url(TicketOrder $o): string
    {
        if (! $o->public_token) {
            $o->update(['public_token' => bin2hex(random_bytes(20))]);
        }

        return route('tk.pdf', [Site::whereKey($o->site_id)->value('code'), $o->public_token]);
    }

    /** Queue the WhatsApp message with the PDF. Quiet when the buyer left no phone or WhatsApp is not switched on. */
    public function send(TicketOrder $o, bool $again = false): void
    {
        try {
            if (! in_array($o->status, ['paid'], true)) {
                return;
            }
            if (! $o->phone) {
                $o->update(['wa_status' => 'no_phone', 'wa_at' => now()]);

                return;
            }
            $e = Event::find($o->event_id);
            $site = Site::find($o->site_id);
            $url = $this->url($o);
            $count = Ticket::where('ticket_order_id', $o->id)->whereIn('status', ['valid', 'used'])->count();
            $body = "Hello {$o->buyer_name}, your ".($count === 1 ? 'ticket' : "$count tickets")." for {$e->name} ".($site ? "at {$site->name} " : '').'are attached. Show the QR code at the entrance. Order '.$o->number.'.';
            app(Messenger::class)->queue('whatsapp', 'ticket', $o->phone, $body, 'ticket-'.$o->id.($again ? '-'.time() : ''), null, $o->site_id, null,
                ['document_url' => $url, 'filename' => 'Tickets-'.$o->number.'.pdf']);
            $o->update(['wa_status' => 'queued', 'wa_at' => now()]);
        } catch (Throwable $x) {
            report($x);
            $o->update(['wa_status' => 'failed', 'wa_at' => now()]);
        }
    }
}
