<?php

namespace App\Http\Controllers;

use App\Models\BrandImage;
use App\Models\Event;
use App\Models\Site;
use App\Models\Website;
use App\Services\GuestBrandService;
use App\Services\OnlineBookingService;
use App\Services\OnlineMenuService;
use App\Services\PublicEvents;
use App\Services\SiteTemplates;
use Illuminate\Http\Request;

/** The venue's public website (pages: home, menu, events, contact) and the stand-alone events page. No sign-in; nothing here takes a guest's data, the buttons go to the order, booking and ticket pages that have their own protection. */
class PublicSiteController extends Controller
{
    public function __construct(private readonly OnlineMenuService $menus) {}

    private function web(string $slug): Website
    {
        $w = Website::with('site')->where('slug', $slug)->where('is_active', true)->firstOrFail();
        abort_unless(SiteTemplates::features($w)['site'] && $w->site?->is_active, 404);

        return $w;
    }

    private function siteByCode(string $code): Site
    {
        return Site::where('code', strtoupper($code))->where('is_active', true)->firstOrFail();
    }

    /** Everything the layout and pages need for one website. */
    private function ctx(Website $w, string $page): array
    {
        $f = SiteTemplates::features($w);
        $site = $w->site;
        $brand = GuestBrandService::clean($w->design ?? []);
        $pages = SiteTemplates::pages($w);
        $reserve = $f['reserve'] && OnlineBookingService::settings($site)['enabled'];
        $order = $f['order'] && $w->mode !== 'qr_menu';
        $links = ['order' => $order ? ($f['store'] ? route('site.order', $w->slug) : route('web.show', $w->slug)) : null, 'contact' => route('site.contact', $w->slug), 'reserve' => $reserve ? route('book.form', $site->code) : null,
            'menu' => $f['menu'] ? route('site.menu', $w->slug) : null, 'events' => $f['events'] ? route('site.events', $w->slug) : null];
        $nav = [['Home', route('site.home', $w->slug), 'home']];
        $f['menu'] && $nav[] = ['Menu', $links['menu'], 'menu'];
        $f['events'] && $nav[] = ['Events', $links['events'], 'events'];
        foreach (SiteTemplates::customPages($w) as $cp) {
            ! empty($cp['nav']) && $nav[] = [$cp['title'], route('site.page', [$w->slug, $cp['slug']]), 'p:'.$cp['slug']];
        }
        $nav[] = ['Contact', route('site.contact', $w->slug), 'contact'];
        $m = $w->marketing ?? [];

        return ['w' => $w, 'site' => $site, 'brand' => $brand, 'pics' => GuestBrandService::images('website', $w->id), 'pages' => $pages, 'p' => SiteTemplates::palette($w), 'tpl' => SiteTemplates::template($w),
            'f' => $f, 'links' => $links, 'nav' => $nav, 'page' => $page, 'title' => ($m['title'] ?? '') !== '' ? $m['title'] : $w->name, 'desc' => (string) ($m['description'] ?? ''), 'social' => array_filter(array_intersect_key($m, array_flip(['facebook', 'instagram', 'x', 'tiktok']))),
            'imgUrl' => fn (BrandImage $i) => route('web.brandimg', [$w->slug, $i->sha1]), 'currency' => $site->currency ?: 'KES', 'name' => $w->name];
    }

    public function home(string $slug)
    {
        $c = $this->ctx($this->web($slug), 'home');
        $c['blocks'] = SiteTemplates::homeBlocks($c['w']);
        $c['events'] = $c['f']['events'] && collect($c['blocks'])->contains('type', 'events') ? PublicEvents::upcoming($c['site'], 6) : [];

        return view('public.web.home', $c);
    }

    /** The builder's live preview: the page as the guest would see it, from the draft in the editor. Nothing is saved. */
    public function draft(Website $w, array $layout, string $tpl, string $which): string
    {
        $w->setRelation('site', $w->site ?? Site::find($w->site_id));
        $sp = $w->site_pages ?? [];
        $sp['layout'] = $layout;
        $w->site_pages = $sp;
        $w->template = array_key_exists($tpl, SiteTemplates::ALL) ? $tpl : SiteTemplates::template($w);
        if ($which === 'home') {
            $c = $this->ctx($w, 'home');
            $c['blocks'] = $layout['home'];
            $c['events'] = $c['f']['events'] ? PublicEvents::upcoming($c['site'], 6) : [];

            return view('public.web.home', $c)->render();
        }
        $pg = collect($layout['pages'])->firstWhere('slug', $which) ?? abort(404);
        $c = $this->ctx($w, 'p:'.$pg['slug']);
        $c['pg'] = $pg;
        $c['title'] = $pg['title'].' · '.$w->name;
        $c['events'] = $c['f']['events'] ? PublicEvents::upcoming($c['site'], 6) : [];

        return view('public.web.page', $c)->render();
    }

    /** One of the venue's own pages, made of the blocks it chose. */
    public function page(string $slug, string $page)
    {
        $w = $this->web($slug);
        $pg = collect(SiteTemplates::customPages($w))->firstWhere('slug', $page) ?? abort(404);
        $c = $this->ctx($w, 'p:'.$pg['slug']);
        $c['pg'] = $pg;
        $c['title'] = $pg['title'].' · '.$w->name;
        $c['events'] = collect($pg['blocks'])->contains('type', 'events') && $c['f']['events'] ? PublicEvents::upcoming($c['site'], 6) : [];

        return view('public.web.page', $c);
    }

    /** Order and pay without leaving the website: the ordering page shown inside the site's own page. */
    public function order(Request $r, string $slug)
    {
        $w = $this->web($slug);
        $f = SiteTemplates::features($w);
        abort_unless($f['order'] && $f['store'] && $w->mode !== 'qr_menu', 404);
        $c = $this->ctx($w, 'order');
        $c['frame'] = route('web.show', array_filter(['slug' => $w->slug, 'embed' => 1, 'table' => $r->query('table')]));
        $c['direct'] = route('web.show', $w->slug);

        return view('public.web.order', $c);
    }

    public function menu(string $slug)
    {
        $w = $this->web($slug);
        abort_unless(SiteTemplates::features($w)['menu'], 404);
        $c = $this->ctx($w, 'menu');
        $c['menu'] = $this->menus->menu($w);

        return view('public.web.menu', $c);
    }

    public function events(string $slug)
    {
        $w = $this->web($slug);
        abort_unless(SiteTemplates::features($w)['events'], 404);
        $c = $this->ctx($w, 'events');
        $c['events'] = PublicEvents::upcoming($c['site']);
        $c['cover'] = fn (array $e) => route('ev.cover', [$c['site']->code, $e['id'], $e['cover']]);

        return view('public.web.events', $c);
    }

    public function contact(string $slug)
    {
        return view('public.web.contact', $this->ctx($this->web($slug), 'contact'));
    }

    /** The stand-alone events page of an outlet, for a venue that has no website. Uses the outlet's own look from the reservation page settings. */
    public function eventsOf(string $code)
    {
        $site = $this->siteByCode($code);
        $brand = GuestBrandService::forSite($site->id);
        [$body, , $head] = GuestBrandService::fontStack($brand['font']);
        $reserve = OnlineBookingService::settings($site)['enabled'];
        $events = PublicEvents::upcoming($site);

        return view('public.web.events', ['w' => null, 'site' => $site, 'brand' => $brand, 'pics' => GuestBrandService::images('site', $site->id), 'pages' => ['hero_title' => $site->name, 'hero_sub' => '', 'footer' => '', 'email' => '', 'highlights' => [], 'offers' => []],
            'p' => ['c' => $brand['color'], 'c_ink' => GuestBrandService::inkFor($brand['color']), 'a' => $brand['accent'], 'a_ink' => GuestBrandService::inkFor($brand['accent']), 'dark' => $brand['mode'] === 'dark', 'font' => $brand['font'], 'body' => $body, 'head' => $head,
                'font_link' => GuestBrandService::fontLink($brand), 'radius' => $brand['radius']], 'tpl' => 'classic', 'f' => ['site' => false, 'menu' => false, 'order' => false, 'reserve' => $reserve, 'events' => true, 'gallery' => false],
            'links' => ['order' => null, 'reserve' => $reserve ? route('book.form', $site->code) : null, 'menu' => null, 'events' => null], 'nav' => [['Events', route('ev.index', $site->code), 'events']], 'page' => 'events',
            'title' => $site->name.' events', 'desc' => 'Upcoming events at '.$site->name, 'social' => [], 'imgUrl' => fn (BrandImage $i) => route('book.image', [$site->code, $i->sha1]), 'currency' => $site->currency ?: 'KES', 'name' => $site->name,
            'events' => $events, 'cover' => fn (array $e) => route('ev.cover', [$site->code, $e['id'], $e['cover']])]);
    }

    /** A listed event's cover picture, only for an event that is on the public list. */
    public function cover(string $code, int $event, string $sha)
    {
        $site = $this->siteByCode($code);
        Event::where('id', $event)->where('site_id', $site->id)->where('is_public', true)->firstOrFail();
        $img = GuestBrandService::find('event', $event, $sha) ?? abort(404);

        return response(base64_decode($img->data), 200, ['Content-Type' => $img->mime, 'Cache-Control' => 'public, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }
}
