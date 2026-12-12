<?php

namespace App\Http\Controllers;

use App\Models\MenuImage;
use App\Models\OnlineOrder;
use App\Models\Website;
use App\Services\OnlineMenuService;
use App\Services\OnlineOrderService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The guest-facing website: QR menu, delivery / collection and dine-in ordering. No sign-in: rate limits, a honeypot, server-side pricing and a final check of everything. */
class PublicOrderController extends Controller
{
    public function __construct(private readonly OnlineOrderService $orders, private readonly OnlineMenuService $menus) {}

    private function site(string $slug): Website
    {
        return Website::with('site', 'menu')->where('slug', $slug)->where('is_active', true)->firstOrFail();
    }

    public function show(Request $r, string $slug)
    {
        $w = $this->site($slug);
        $table = $w->mode === 'dine_in' ? trim((string) $r->query('table', '')) : '';
        $tables = $w->mode === 'dine_in' ? collect($this->orders->tables($w->site))->flatMap(fn ($s) => $s['tables'])->all() : [];
        $table = $table !== '' ? (collect($tables)->first(fn ($t) => mb_strtolower($t) === mb_strtolower($table)) ?? '') : '';

        return view('public.site', ['embed' => $r->boolean('embed'), 'w' => $w, 'menu' => $this->menus->menu($w), 'table' => $table, 'tables' => $tables, 'rules' => OnlineOrderService::rules($w), 'zones' => $this->orders->zones($w->site),
            'mpesa' => app(\App\Services\MpesaService::class)->stkReady(), 'card' => app(\App\Services\PesapalService::class)->ready(), 'key' => bin2hex(random_bytes(12)),
            'open' => OnlineOrderService::status($w), 'siteLat' => $w->site->latitude, 'siteLng' => $w->site->longitude]);
    }

    /** The guest who proved their email with a code (the same sign-in as the loyalty app), or null. */
    private function member(Request $r): ?\App\Models\Customer
    {
        $t = (string) $r->input('member', '');
        $row = $t !== '' ? \App\Services\MemberPortal::findToken($t) : null;

        return $row ? app(\App\Services\CustomerService::class)->resolve((int) $row->customer_id) : null;
    }

    /** POST member/code {email, name?}: emails a six-digit code. Always answers the same, so it never reveals who has an account. */
    public function memberCode(Request $r, string $slug)
    {
        $this->site($slug);
        $in = $r->validate(['email' => ['required', 'email', 'max:190'], 'name' => ['nullable', 'string', 'max:100']]);
        \App\Services\MemberPortal::enabled() && app(\App\Services\MemberPortal::class)->requestCode($in['email'], $in['name'] ?? null, $r->ip());

        return response()->json(['ok' => true, 'message' => 'If that address can join, a code is on its way.']);
    }

    /** POST member/verify {email, code, marketing?}: signs the guest in, creating their customer record and rewards account the first time. */
    public function memberVerify(Request $r, string $slug)
    {
        $this->site($slug);
        $in = $r->validate(['email' => ['required', 'email', 'max:190'], 'code' => ['required', 'string', 'max:10'], 'marketing' => ['nullable', 'boolean']]);
        try {
            $res = app(\App\Services\MemberPortal::class)->verify($in['email'], $in['code'], 'website '.$slug, (bool) ($in['marketing'] ?? false));
        } catch (\App\Support\ApiError $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        $row = \App\Services\MemberPortal::findToken($res['token']);

        return response()->json(['ok' => true, 'token' => $res['token'], 'created' => $res['created']] + $this->orders->memberInfo(app(\App\Services\CustomerService::class)->resolve((int) $row->customer_id)));
    }

    /** POST member/me {member}: who the token belongs to, for when the page is reloaded. */
    public function memberMe(Request $r, string $slug)
    {
        $this->site($slug);
        $c = $this->member($r);

        return $c ? response()->json(['ok' => true] + $this->orders->memberInfo($c)) : response()->json(['ok' => false], 401);
    }

    public function quote(Request $r, string $slug)
    {
        $w = $this->site($slug);
        try {
            return response()->json(['ok' => true] + $this->orders->quote($w, $r->all(), $this->member($r)));
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'errors' => $e->errors(), 'message' => collect($e->errors())->flatten()->first()], 422);
        }
    }

    public function place(Request $r, string $slug)
    {
        $w = $this->site($slug);
        if ($r->filled('website')) {   // the honeypot: people leave it empty
            return response()->json(['ok' => false, 'message' => 'Could not place the order.'], 422);
        }
        try {
            $res = $this->orders->place($w, $r->all(), $this->member($r));
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'errors' => $e->errors(), 'message' => collect($e->errors())->flatten()->first()], 422);
        }
        $o = $res['order'];
        if (($res['pay']['kind'] ?? '') === 'error') {
            return response()->json(['ok' => false, 'message' => $res['pay']['message']], 422);
        }

        return response()->json(['ok' => true, 'number' => $o->number, 'url' => route('web.order', [$w->slug, $o->token]), 'pay' => $res['pay']]);
    }

    public function order(string $slug, string $token)
    {
        $w = $this->site($slug);
        $o = OnlineOrder::where('website_id', $w->id)->where('token', $token)->firstOrFail();
        $o = $this->orders->refreshPayment($o);

        return view('public.order', ['w' => $w, 'o' => $o]);
    }

    public function state(string $slug, string $token)
    {
        $w = $this->site($slug);
        $o = $this->orders->refreshPayment(OnlineOrder::where('website_id', $w->id)->where('token', $token)->firstOrFail());

        return response()->json(['status' => $o->status, 'payment' => $o->payment_status, 'note' => $o->payment_status === 'failed' ? (string) $o->payment_ref : null]);
    }

    /** GET stock: the items sold out right now, so a page that has been open a while greys them out. */
    public function stock(string $slug)
    {
        $w = $this->site($slug);

        return response()->json(['sold_out' => \App\Models\OnlineSoldout::where('site_id', $w->site_id)->pluck('sku')->map(fn ($s) => mb_strtolower($s))->unique()->values()]);
    }

    /** The venue's own logo, cover or gallery picture for this website. */
    public function brandImage(string $slug, string $sha)
    {
        $w = $this->site($slug);
        $img = \App\Services\GuestBrandService::find('website', $w->id, $sha) ?? abort(404);

        return response(base64_decode($img->data), 200, ['Content-Type' => $img->mime, 'Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function image(string $slug, string $sha)
    {
        $this->site($slug);
        $img = MenuImage::find($sha) ?? abort(404);

        return response(base64_decode($img->data), 200, ['Content-Type' => $img->mime, 'Cache-Control' => 'public, max-age=86400', 'ETag' => '"'.$img->sha1.'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function color(Website $w): string
    {
        $c = (string) (($w->design ?? [])['color'] ?? '#072D59');

        return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? $c : '#072D59';
    }

    /** The web app manifest: what makes the menu installable on a phone's home screen. */
    public function manifest(string $slug)
    {
        $w = $this->site($slug);
        $base = rtrim(parse_url(route('web.show', $w->slug), PHP_URL_PATH), '/').'/';
        $icons = [];
        foreach ([192, 512] as $px) {
            $icons[] = ['src' => route('web.icon', [$w->slug, $px], false), 'sizes' => "{$px}x{$px}", 'type' => 'image/png', 'purpose' => 'any'];
            $icons[] = ['src' => route('web.icon', [$w->slug, $px], false), 'sizes' => "{$px}x{$px}", 'type' => 'image/png', 'purpose' => 'maskable'];
        }

        return response()->json([
            'name' => $w->name, 'short_name' => \Illuminate\Support\Str::limit($w->name, 14, ''), 'description' => (string) (($w->design ?? [])['headline'] ?? ''),
            'start_url' => $base.'?source=pwa', 'scope' => $base, 'display' => 'standalone', 'orientation' => 'portrait',
            'background_color' => '#ffffff', 'theme_color' => $this->color($w), 'icons' => $icons,
        ])->header('Content-Type', 'application/manifest+json')->header('Cache-Control', 'public, max-age=3600');
    }

    /** The service worker: the page and menu pictures are kept so the menu opens instantly and still shows with no signal. Orders always need the network. */
    public function worker(string $slug)
    {
        $w = $this->site($slug);
        $base = rtrim(parse_url(route('web.show', $w->slug), PHP_URL_PATH), '/').'/';
        $js = <<<JS
const V = 'mensa-web-{$w->slug}-v1', BASE = '{$base}';
self.addEventListener('install', e => { self.skipWaiting(); });
self.addEventListener('activate', e => e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k.startsWith('mensa-web-{$w->slug}-') && k !== V).map(k => caches.delete(k)))).then(() => self.clients.claim())));
self.addEventListener('fetch', e => {
  const r = e.request, u = new URL(r.url);
  if (r.method !== 'GET' || u.origin !== location.origin || !u.pathname.startsWith(BASE)) return;
  if (/\/(order|quote|member)(\/|$)/.test(u.pathname.slice(BASE.length - 1))) return;                       // live order pages are never cached
  if (/\/(img|brand)\//.test(u.pathname) || u.pathname.endsWith('.png')) {                                        // pictures: cache first
    e.respondWith(caches.open(V).then(c => c.match(r).then(m => m || fetch(r).then(n => { if (n.ok) c.put(r, n.clone()); return n; }))));
    return;
  }
  if (r.mode === 'navigate') {                                                                                     // the menu page: fresh when online, saved copy when not
    e.respondWith(fetch(r).then(n => { if (n.ok) caches.open(V).then(c => c.put(BASE, n.clone())); return n; }).catch(() => caches.match(BASE).then(m => m || new Response('You are offline.', {status: 503}))));
  }
});
JS;

        return response($js, 200, ['Content-Type' => 'application/javascript', 'Cache-Control' => 'no-cache', 'Service-Worker-Allowed' => $base]);
    }

    /** The app icon: the logo on the brand colour (or the platform mark when no logo is uploaded). */
    public function icon(string $slug, int $size)
    {
        $w = $this->site($slug);
        abort_unless(in_array($size, [180, 192, 512], true), 404);
        $logo = \App\Services\GuestBrandService::images('website', $w->id)['logo'] ?? null;
        if ($logo && function_exists('imagecreatefromstring') && ($src = @imagecreatefromstring(base64_decode($logo->data)))) {
            $im = imagecreatetruecolor($size, $size);
            [$r, $g, $b] = sscanf($this->color($w), '#%02x%02x%02x');
            imagefilledrectangle($im, 0, 0, $size, $size, imagecolorallocate($im, $r, $g, $b));
            $pad = (int) ($size * 0.18);
            $sw = imagesx($src);
            $sh = imagesy($src);
            $scale = min(($size - 2 * $pad) / max(1, $sw), ($size - 2 * $pad) / max(1, $sh));
            $dw = (int) ($sw * $scale);
            $dh = (int) ($sh * $scale);
            imagealphablending($im, true);
            imagecopyresampled($im, $src, (int) (($size - $dw) / 2), (int) (($size - $dh) / 2), 0, 0, $dw, $dh, $sw, $sh);
            ob_start();
            imagepng($im);
            $png = (string) ob_get_clean();

            return response($png, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=86400']);
        }

        return response()->file(public_path("brand/icon-{$size}.png"), ['Cache-Control' => 'public, max-age=86400']);
    }
}
