<?php

namespace App\Http\Controllers;

use App\Services\GuestBrandService;
use App\Models\ConfigEntry;
use App\Models\ExternalMenu;
use App\Models\OnlineOrder;
use App\Models\Site;
use App\Models\Website;
use App\Services\ConfigService;
use App\Services\Audit;
use App\Services\Geo;
use App\Services\OnlineMenuService;
use App\Services\OnlineOrderService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Website builder: QR menus, delivery / collection sites and dine-in ordering, their web menus, zones and orders. */
class WebsiteController extends Controller
{
    public function __construct(private readonly OnlineOrderService $orders, private readonly OnlineMenuService $menus) {}

    private function sites(Request $r)
    {
        return Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get();
    }

    // ------------------------------------------------------------------ websites

    public function index(Request $r)
    {
        $sites = $this->sites($r);

        return view('online.index', ['websites' => Website::with('site', 'menu')->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'canEdit' => $r->user()->allows('config.edit'),
            'open' => OnlineOrder::whereIn('site_id', $sites->pluck('id'))->whereNotIn('status', ['completed', 'cancelled'])->count()]);
    }

    public function edit(Request $r, ?Website $website = null)
    {
        $sites = $this->sites($r);
        $website && abort_unless($sites->contains('id', $website->site_id), 404);

        return view('online.edit', ['w' => $website, 'sites' => $sites, 'menus' => ExternalMenu::where('is_active', true)->orderBy('name')->get(), 'tab' => (string) $r->query('tab', 'main'),
            'canEdit' => $r->user()->allows('config.edit'), 'preview' => $website ? $this->menus->menu($website)['count'] : 0, 'pics' => $website ? GuestBrandService::images('website', $website->id) : null]);
    }

    public function save(Request $r, ?Website $website = null)
    {
        abort_unless($r->user()->allows('config.edit'), 403);
        $sites = $this->sites($r);
        if ($website && $r->input('tab', 'main') !== 'main') {   // the other tabs do not send the Main fields: validate them as they are
            $r->merge(['name' => $website->name, 'slug' => $website->slug, 'mode' => $website->mode, 'site_id' => $website->site_id]);
        }
        $in = $r->validate([
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['required', 'regex:/^[a-z0-9](?:[a-z0-9-]{0,58}[a-z0-9])?$/', Rule::unique('websites', 'slug')->ignore($website?->id)],
            'mode' => ['required', Rule::in(array_keys(Website::MODES))],
            'site_id' => ['required', Rule::in($sites->pluck('id')->all())],
            'menu_id' => ['nullable', 'exists:external_menus,id'],
            'domain' => ['nullable', 'string', 'max:120'],
            'qr_size' => ['nullable', 'integer', 'between:64,512'],
            'design.color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'design.accent' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'design.mode' => ['nullable', Rule::in(array_keys(GuestBrandService::MODES))], 'design.font' => ['nullable', Rule::in(array_keys(GuestBrandService::FONTS))], 'design.radius' => ['nullable', Rule::in(array_keys(GuestBrandService::RADII))], 'design.layout' => ['nullable', Rule::in(array_keys(GuestBrandService::LAYOUTS))], 'design.show_gallery' => ['nullable', 'boolean'], 'design.headline' => ['nullable', 'string', 'max:120'], 'design.about' => ['nullable', 'string', 'max:600'],
            'design.hours' => ['nullable', 'string', 'max:200'], 'design.address' => ['nullable', 'string', 'max:200'], 'design.phone' => ['nullable', 'string', 'max:40'],
            'marketing.title' => ['nullable', 'string', 'max:70'], 'marketing.description' => ['nullable', 'string', 'max:160'],
            'marketing.facebook' => ['nullable', 'url', 'max:200'], 'marketing.instagram' => ['nullable', 'url', 'max:200'], 'marketing.x' => ['nullable', 'url', 'max:200'], 'marketing.tiktok' => ['nullable', 'url', 'max:200'],
            'payments' => ['nullable', 'array'], 'payments.*' => [Rule::in(array_keys(Website::PAYMENTS))],
            'user_fields' => ['nullable', 'array'], 'user_fields.*' => [Rule::in(array_keys(Website::FIELDS))],
            'template' => ['nullable', Rule::in(array_keys(\App\Services\SiteTemplates::ALL))], 'site_pages' => ['nullable', 'array'], 'site_pages.email' => ['nullable', 'email', 'max:120'],
            'rules.min_order' => ['nullable', 'numeric', 'min:0'], 'rules.lead_minutes' => ['nullable', 'integer', 'between:0,480'],
        ], ['slug.regex' => 'Use lower-case letters, digits and hyphens, for example my-restaurant.', 'slug.unique' => 'That address is taken. Choose another.']);
        if (isset($in['design'])) {
            $in['design'] = GuestBrandService::clean($in['design']);
        }
        if ($website && isset($in['site_pages']) && $r->input('tab') === 'pages') {   // the page builder: only the home order and the venue's own pages change
            $pics = GuestBrandService::images('website', $website->id);
            $shas = collect([$pics['logo'], $pics['cover']])->filter()->merge($pics['gallery'])->pluck('sha1')->all();
            $in['site_pages'] = array_replace($website->site_pages ?? [], \App\Services\SiteTemplates::cleanBuilder($in['site_pages'], $shas));
        } elseif (isset($in['site_pages'])) {                                            // the Website pages tab: the words, kept next to what the builder saved
            $in['site_pages'] = array_replace($website?->site_pages ?? [], \App\Services\SiteTemplates::cleanPages($in['site_pages']));
        }
        if ($website && $r->input('tab') === 'site') {
            $in['features'] = collect(array_keys(\App\Services\SiteTemplates::FEATURES))->mapWithKeys(fn ($k) => [$k => $r->boolean('features.'.$k)])->all();
        }
        $in['is_active'] = $r->boolean('is_active', true);
        $in['payments'] = array_values($in['payments'] ?? ($website ? [] : ['cash']));
        $in['user_fields'] = array_values($in['user_fields'] ?? []);
        $in['rules'] = ($in['rules'] ?? []) + ['accepting' => $r->boolean('rules_accepting', true), 'delivery' => $r->boolean('rules_delivery', true), 'pickup' => $r->boolean('rules_pickup', true), 'auto_settle' => $r->boolean('rules_auto_settle', true), 'etims' => $r->boolean('rules_etims', false)];
        if (! $website) {
            $in['payments'] = $in['payments'] ?: ['cash'];
        }
        $hours = [];
        foreach (array_keys(OnlineOrderService::DAYS) as $d) {
            $o = (string) $r->input("hours.$d.open", '');
            $c = (string) $r->input("hours.$d.close", '');
            preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $o) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $c) && $hours[$d] = ['open' => $o, 'close' => $c];
        }
        if ($website && $r->input('tab') === 'hours') {   // opening hours: change only these two settings
            $website->update(['rules' => array_replace($website->rules ?? [], ['hours' => $hours, 'last_order_minutes' => max(0, min(240, (int) $r->input('last_order_minutes', 0)))])]);
            Audit::record('website.saved', 'website', $website->slug, null, ['hours' => count($hours)], null, $website->site_id);

            return redirect()->route('online.edit', [$website, 'tab' => 'hours'])->with('ok', 'Opening hours saved.'.($hours ? '' : ' With no hours the website takes orders whenever it is switched on.'));
        }
        if ($website) {   // a tab only sends its own fields: leave the others as they were
            $tab = (string) $r->input('tab', 'main');
            $keep = ['main' => ['name', 'slug', 'mode', 'site_id', 'menu_id', 'domain', 'is_active'], 'design' => ['design'], 'marketing' => ['marketing'], 'payments' => ['payments', 'rules'],
                'dine' => ['user_fields', 'qr_size'], 'site' => ['template', 'site_pages', 'features'], 'pages' => ['site_pages']][$tab] ?? [];
            $in = array_intersect_key($in, array_flip($keep));
            if ($tab === 'payments') {
                $in['rules'] = array_replace($website->rules ?? [], $in['rules']);
            }
            $website->update($in);
        } else {
            $website = Website::create($in);
        }
        Audit::record('website.saved', 'website', $website->slug, null, ['mode' => $website->mode], null, $website->site_id);

        return redirect()->route('online.edit', [$website, 'tab' => $r->input('tab', 'main')])->with('ok', 'Saved. '.($website->mode === 'qr_menu' ? '' : 'Orders arrive on the tills of '.$website->site->name.'.'));
    }

    public function destroy(Request $r, Website $website)
    {
        abort_unless($r->user()->allows('config.edit') && $this->sites($r)->contains('id', $website->site_id), 403);
        $website->update(['is_active' => false]);

        return redirect()->route('online.index')->with('ok', 'The website is switched off. Its link now shows nothing; its orders are kept.');
    }

    public function qr(Request $r, Website $website)
    {
        abort_unless($this->sites($r)->contains('id', $website->site_id), 404);

        return view('online.qr', ['w' => $website, 'tables' => $website->mode === 'dine_in' ? $this->orders->tables($website->site) : []]);
    }

    // ------------------------------------------------------------------ sold out

    /** The items an outlet cannot prepare right now: set here, or by the till's own out-of-stock list. */
    public function stock(Request $r)
    {
        $webs = Website::with('site')->whereIn('site_id', $this->sites($r)->pluck('id'))->where('mode', '!=', 'qr_menu')->orderBy('name')->get();
        $w = $webs->firstWhere('id', (int) $r->query('w')) ?? $webs->first();
        $menu = $w ? $this->menus->menu($w) : ['categories' => [], 'count' => 0];
        $rows = $w ? \App\Models\OnlineSoldout::where('site_id', $w->site_id)->get()->groupBy(fn ($x) => mb_strtolower($x->sku)) : collect();

        return view('online.stock', ['webs' => $webs, 'w' => $w, 'menu' => $menu, 'rows' => $rows]);
    }

    public function stockToggle(Request $r)
    {
        $in = $r->validate(['website' => ['required', 'integer'], 'sku' => ['required', 'string', 'max:60'], 'note' => ['nullable', 'string', 'max:120'], 'back' => ['nullable', 'boolean']]);
        $w = Website::findOrFail($in['website']);
        abort_unless($this->sites($r)->contains('id', $w->site_id), 404);
        $sku = mb_strtolower($in['sku']);
        $q = \App\Models\OnlineSoldout::where('site_id', $w->site_id)->where('sku', $sku)->where('source', 'bo');
        if (! empty($in['back'])) {
            $q->delete();
            Audit::record('online.soldout.cleared', 'website', $w->slug, null, ['sku' => $sku], null, $w->site_id);
        } else {
            \App\Models\OnlineSoldout::firstOrCreate(['site_id' => $w->site_id, 'sku' => $sku, 'source' => 'bo'], ['note' => $in['note'] ?? null, 'set_by' => $r->user()->id]);
            Audit::record('online.soldout.set', 'website', $w->slug, null, ['sku' => $sku], null, $w->site_id);
        }
        if ($r->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('online.stock', ['w' => $w->id])->with('ok', ! empty($in['back']) ? 'Back on the menu.' : 'Marked sold out. Guests can no longer order it.');
    }

    // ------------------------------------------------------------------ pictures (logo, cover, gallery)

    public function brandUpload(Request $r, Website $website, GuestBrandService $brand)
    {
        abort_unless($this->sites($r)->contains('id', $website->site_id), 404);
        $r->validate(['image' => ['required', 'file', 'max:8192'], 'role' => ['required', Rule::in(GuestBrandService::ROLES)], 'caption' => ['nullable', 'string', 'max:120']]);
        try {
            $brand->upload($r->user(), 'website', $website->id, $website->site_id, (string) $r->input('role'), $r->file('image'), $r->input('caption'));
        } catch (\App\Support\ApiError $e) {
            return back()->withErrors(['image' => $e->getMessage()]);
        }

        return redirect()->route('online.edit', [$website, 'tab' => 'design'])->with('ok', 'Picture added.');
    }

    public function brandRemove(Request $r, Website $website, int $image, GuestBrandService $brand)
    {
        abort_unless($this->sites($r)->contains('id', $website->site_id), 404);
        try {
            $brand->remove($r->user(), 'website', $website->id, $website->site_id, $image);
        } catch (\App\Support\ApiError $e) {
            return back()->withErrors(['image' => $e->getMessage()]);
        }

        return redirect()->route('online.edit', [$website, 'tab' => 'design'])->with('ok', 'Picture removed.');
    }

    // ------------------------------------------------------------------ web menus

    public function menuIndex(Request $r)
    {
        return view('online.menus', ['menus' => ExternalMenu::orderBy('name')->get(), 'canEdit' => $r->user()->allows('config.edit')]);
    }

    public function menuEdit(Request $r, ?ExternalMenu $menu = null)
    {
        $items = ConfigEntry::where('entity', 'item')->where('is_active', true)->orderBy('name')->get(['code', 'name']);
        $chosen = collect($menu?->items ?? [])->keyBy(fn ($i) => mb_strtolower($i['sku']));

        return view('online.menu-edit', ['menu' => $menu, 'items' => $items, 'chosen' => $chosen, 'canEdit' => $r->user()->allows('config.edit')]);
    }

    public function menuSave(Request $r, ?ExternalMenu $menu = null)
    {
        abort_unless($r->user()->allows('config.edit'), 403);
        $in = $r->validate(['name' => ['required', 'string', 'max:100'], 'auto' => ['nullable', 'boolean']]);
        $rows = [];
        foreach ((array) $r->input('show', []) as $sku => $_) {
            $row = (array) ($r->input('row', [])[$sku] ?? []);
            $price = trim((string) ($row['price'] ?? ''));
            if ($price !== '' && (! is_numeric($price) || (float) $price < 0)) {
                return back()->withInput()->withErrors(['form' => "The price for $sku must be a number."]);
            }
            $rows[] = ['sku' => (string) $sku, 'hidden' => false, 'name' => Str::limit(trim((string) ($row['name'] ?? '')), 100, ''), 'description' => Str::limit(trim((string) ($row['description'] ?? '')), 300, ''), 'price' => $price];
        }
        $data = ['name' => $in['name'], 'auto' => $r->boolean('auto'), 'items' => $r->boolean('auto') ? [] : $rows];
        $menu ? $menu->update($data) : ($menu = ExternalMenu::create($data));

        return redirect()->route('online.menus')->with('ok', 'Menu saved: '.($menu->auto ? 'everything the outlet sells' : count($rows).' item(s)').'.');
    }

    // ------------------------------------------------------------------ delivery zones on a map

    public function zones(Request $r)
    {
        $sites = $this->sites($r);

        return view('online.zones', ['zones' => ConfigEntry::where('entity', 'delivery_zone')->where('is_active', true)->orderBy('name')->get(), 'sites' => $sites, 'canEdit' => $r->user()->allows('config.edit')]);
    }

    public function zoneMap(Request $r, int $id)
    {
        $z = ConfigEntry::where('entity', 'delivery_zone')->findOrFail($id);
        $site = Site::visibleTo($r->user())->whereIn('id', $z->site_ids ?: Site::pluck('id'))->whereNotNull('latitude')->first() ?? Site::visibleTo($r->user())->first();

        return view('online.zone-map', ['z' => $z, 'site' => $site, 'canEdit' => $r->user()->allows('config.edit')]);
    }

    public function zoneMapSave(Request $r, int $id)
    {
        $z = ConfigEntry::where('entity', 'delivery_zone')->findOrFail($id);
        $shape = (string) $r->input('shape');
        $data = $z->data ?? [];
        $data['shape'] = in_array($shape, ['district', 'radius', 'polygon'], true) ? $shape : 'district';
        $data['radius_m'] = $shape === 'radius' ? (int) $r->input('radius_m') : ($data['radius_m'] ?? null);
        $data['polygon'] = $shape === 'polygon' ? (string) $r->input('polygon') : ($data['polygon'] ?? '');
        try {
            app(ConfigService::class)->save($r->user(), 'delivery_zone', $z, ['name' => $z->name, 'code' => $z->code, 'is_active' => true, 'site_ids' => $z->site_ids ?? []] + $data);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        } catch (ApiError $e) {
            return back()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('online.zones')->with('ok', 'Zone saved. The website uses it at once; the tills get the change within seconds.');
    }

    // ------------------------------------------------------------------ orders

    public function ordersIndex(Request $r)
    {
        $sites = $this->sites($r);
        $q = OnlineOrder::with('website')->whereIn('site_id', $sites->pluck('id'))->latest('id');
        $r->query('status') && $q->where('status', (string) $r->query('status'));

        return view('online.orders', ['orders' => $q->limit(100)->get(), 'canEdit' => $r->user()->allows('config.edit')]);
    }

    public function orderStatus(Request $r, OnlineOrder $order)
    {
        abort_unless($r->user()->allows('config.edit') && $this->sites($r)->contains('id', $order->site_id), 403);
        $to = (string) $r->input('status');
        abort_unless(in_array($to, ['cancelled'], true), 422);
        if ($order->pos_pulled_at) {
            return back()->withErrors(['form' => 'The till already has this order. Cancel it on the till.']);
        }
        $order->update(['status' => 'cancelled']);
        $this->orders->releaseLoyalty($order);

        return back()->with('ok', 'Order '.$order->number.' cancelled before it reached the till.'.($order->payment_status === 'paid' ? ' It was paid online: refund it from your payment provider.' : ''));
    }
}
