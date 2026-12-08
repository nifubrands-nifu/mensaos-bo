<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Event;
use App\Models\Site;
use App\Models\TicketImage;
use App\Models\TicketTemplate;
use App\Services\BookingService;
use App\Services\TicketDesign;
use App\Support\TicketPdf;
use Illuminate\Http\Request;

/** The ticket template editor: how a site's tickets look, and a real PDF preview of each design. */
class TicketDesignController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly TicketDesign $svc) {}

    public function index(Request $r)
    {
        BookingService::need($r->user(), 'bookings.view');
        $ids = $r->user()->siteIds();
        $sites = Site::when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('name')->get();
        $sel = $r->filled('template') ? TicketTemplate::find((int) $r->input('template')) : null;
        $siteId = $sel?->site_id ?: ($r->filled('site') ? (int) $r->input('site') : null);
        $templates = $this->svc->templatesFor($siteId);
        $pics = $sel ? TicketImage::where('owner_type', 'template')->where('owner_id', $sel->id)->pluck('role')->all() : [];

        return view('banqueting.ticket_designs', ['templates' => $templates, 'sel' => $sel, 'sites' => $sites, 'siteId' => $siteId, 'pics' => $pics, 'layouts' => TicketDesign::LAYOUTS,
            'can' => $r->user()->allows('bookings.setup'), 'events' => Event::where('is_ticketed', true)->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderByDesc('starts_at')->limit(30)->get(['id', 'name'])]);
    }

    public function save(Request $r)
    {
        return $this->guard(function () use ($r) {
            $t = $r->filled('id') ? TicketTemplate::findOrFail($r->input('id')) : null;
            $t = $this->svc->save($r->user(), $t, $r->all() + ['show_logo' => $r->boolean('show_logo'), 'is_default' => $r->boolean('is_default')]);
            foreach (array_keys(TicketDesign::ROLES) as $role) {
                if ($r->boolean("remove_$role")) {
                    $this->svc->removeImage($r->user(), 'template', $t->id, $role);
                }
                if ($r->hasFile($role)) {
                    $this->svc->putImage($r->user(), 'template', $t->id, $role, $r->file($role));
                }
            }

            return redirect()->route('bq.tickets.designs', ['template' => $t->id])->with('ok', 'Ticket design saved.');
        });
    }

    public function delete(Request $r, TicketTemplate $template)
    {
        return $this->guard(function () use ($r, $template) {
            $this->svc->delete($r->user(), $template);

            return redirect()->route('bq.tickets.designs')->with('ok', 'Design deleted. Events that used it now use the default.');
        });
    }

    /** The sample ticket for a design that is not saved yet (or none at all): drawn from the colour, layout and words in the query. The store logo shows if there is one. */
    public function sample(Request $r)
    {
        BookingService::need($r->user(), 'bookings.view');
        $siteId = $r->filled('site') ? (int) $r->input('site') : null;
        if ($siteId && ! $r->user()->canSeeSite($siteId)) {
            $siteId = null;
        }
        $design = $this->svc->forEvent(new Event(['id' => 0, 'site_id' => $siteId]));
        $layout = (string) $r->input('layout', 'standard');
        $accent = (string) $r->input('accent', '#21594D');
        $design['layout'] = isset(TicketDesign::LAYOUTS[$layout]) ? $layout : 'standard';
        $design['accent'] = preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? $accent : '#21594D';
        $design['show_logo'] = $r->boolean('show_logo', true);
        $design['tagline'] = mb_substr((string) $r->input('tagline', 'An evening of wine and live jazz'), 0, 160);
        $design['footer'] = mb_substr((string) $r->input('footer', ''), 0, 200);
        $site = $siteId ? Site::find($siteId) : null;

        return response(TicketPdf::make([$this->sampleRow($site?->name, $design)]), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="ticket-preview.pdf"']);
    }

    /** @param array<string, mixed> $design */
    private function sampleRow(?string $siteName, array $design): array
    {
        return ['site' => $siteName ?? 'Your venue', 'event' => 'Valentine Dinner', 'when' => 'Sat 14 Feb 2026, 19:00', 'where' => 'Garden Terrace - '.($siteName ?? 'Your venue'),
            'holder' => 'Amina Wanjiru', 'type' => 'Couple package', 'kind' => 'Package', 'note' => 'Worth 1,500.00 off your bill on the night', 'code' => 'TK7M2Q9XWZ',
            'lines' => ['1 x Prawn starter', '1 x Beef fillet', '1 x Chocolate fondant', '1 x Glass of wine'], 'order' => 'TKO-000123', 'design' => $design, 'tagline' => $design['tagline']];
    }

    /** A real PDF of one sample ticket, drawn with the design as saved. With ?event= it uses that event's own picture and words. */
    public function preview(Request $r, TicketTemplate $template)
    {
        BookingService::need($r->user(), 'bookings.view');
        $e = $r->filled('event') ? Event::find((int) $r->input('event')) : null;
        $design = $e ? $this->svc->forEvent($e->replicate()->forceFill(['id' => $e->id, 'ticket_template_id' => $template->id])) : $this->svc->forEvent(new Event(['id' => 0, 'ticket_template_id' => $template->id, 'site_id' => $template->site_id]));
        $site = Site::find($e?->site_id ?: $template->site_id);
        $row = ['site' => $site?->name ?? 'Your venue', 'event' => $e->name ?? 'Valentine Dinner', 'when' => 'Sat 14 Feb 2026, 19:00', 'where' => 'Garden Terrace - '.($site?->name ?? 'Your venue'),
            'holder' => 'Amina Wanjiru', 'type' => 'Couple package', 'kind' => 'Package', 'note' => 'Worth 1,500.00 off your bill on the night', 'code' => 'TK7M2Q9XWZ',
            'lines' => ['1 x Prawn starter', '1 x Beef fillet', '1 x Chocolate fondant', '1 x Glass of wine'], 'order' => 'TKO-000123', 'design' => $design, 'tagline' => $design['tagline']];

        return response(TicketPdf::make([$row]), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="ticket-preview.pdf"']);
    }
}
