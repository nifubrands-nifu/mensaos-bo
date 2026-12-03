<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\StoreBrand;
use App\Services\LoyaltyCampaigns;
use App\Services\MemberIdentity;
use App\Services\StoreBranding;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The guest PWA's store face and identity code. Brand endpoints are public (they carry only what a store chose to publish); identity and offers need a signed-in member. */
class MemberBrandController extends Controller
{
    public function __construct(private readonly StoreBranding $brands) {}

    private function publishedSite(string $code): Site
    {
        $site = Site::where('code', $code)->where('is_active', true)->first();
        ($site && StoreBrand::where('site_id', $site->id)->where('published', true)->exists()) || throw new ApiError('That store is not on the app.', 'NOT_FOUND', 404);

        return $site;
    }

    /** GET brand?store=CODE — one store's face; without a code, the list of stores the guest can pick. */
    public function brand(Request $r): JsonResponse
    {
        $code = trim((string) $r->query('store', ''));
        if ($code !== '') {
            return response()->json(['ok' => true, 'brand' => $this->brands->publicPayload($this->publishedSite($code))])->header('Cache-Control', 'public, max-age=60');
        }
        $stores = Site::where('is_active', true)->orderBy('name')->get()->map(fn ($s) => $this->brands->publicPayload($s))->filter()->values();

        return response()->json(['ok' => true, 'stores' => $stores, 'business' => config('app.name')])->header('Cache-Control', 'public, max-age=60');
    }

    public function image(string $code, string $kind): Response
    {
        in_array($kind, ['logo', 'hero'], true) || throw new ApiError('Not found.', 'NOT_FOUND', 404);
        $b = StoreBrand::where('site_id', $this->publishedSite($code)->id)->first();
        $data = $kind === 'logo' ? $b->logo_data : $b->hero_data;
        $mime = $kind === 'logo' ? $b->logo_mime : $b->hero_mime;
        $data || throw new ApiError('Not found.', 'NOT_FOUND', 404);

        return response(base64_decode($data), 200, ['Content-Type' => $mime, 'Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** GET manifest/{code} — the install manifest, so "Add to home screen" carries this store's name, colours and logo. */
    public function manifest(string $code): JsonResponse
    {
        $site = $this->publishedSite($code);
        $b = $this->brands->publicPayload($site);
        $icon = $b['logo'] ?? null;
        $icons = $icon ? [['src' => $icon, 'sizes' => '192x192', 'type' => StoreBrand::where('site_id', $site->id)->value('logo_mime') ?: 'image/png', 'purpose' => 'any'],
            ['src' => $icon, 'sizes' => '512x512', 'type' => StoreBrand::where('site_id', $site->id)->value('logo_mime') ?: 'image/png', 'purpose' => 'any']] : [['src' => '/app/member/icon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml']];

        return response()->json(['name' => $b['name'], 'short_name' => mb_substr($b['name'], 0, 12), 'start_url' => '/app/member/?store='.rawurlencode($code), 'scope' => '/app/member/', 'display' => 'standalone',
            'background_color' => $b['primary'], 'theme_color' => $b['primary'], 'icons' => $icons])->header('Content-Type', 'application/manifest+json')->header('Cache-Control', 'public, max-age=300');
    }

    /** POST identity {store?} — a fresh one-time code for the QR. */
    public function identity(Request $r, MemberIdentity $svc): JsonResponse
    {
        $in = $r->validate(['store' => ['nullable', 'string', 'max:30']]);
        $site = ! empty($in['store']) ? $this->publishedSite($in['store']) : null;

        return response()->json(['ok' => true] + $svc->issue($r->attributes->get('member'), $site));
    }

    /** GET offers?store= — the campaigns that are live for this guest now (names and descriptions only; amounts are decided at the till). */
    public function offers(Request $r): JsonResponse
    {
        $site = $this->publishedSite((string) $r->query('store', ''));
        $c = $r->attributes->get('member');
        $out = app(LoyaltyCampaigns::class)->activeFor($site, now())->map(fn ($x) => ['code' => $x->code, 'name' => $x->name, 'description' => $x->description, 'ends_on' => $x->ends_on?->toDateString()])->values();

        return response()->json(['ok' => true, 'offers' => $out, 'birthday_set' => (bool) $c->birthday]);
    }

    /** GET wallet — the guest's own balances, recent movements, and the offline secrets for programs that allow offline spending. */
    public function wallet(Request $r, \App\Services\WalletService $w): JsonResponse
    {
        $c = $r->attributes->get('member');
        $out = [];
        foreach (\Illuminate\Support\Facades\DB::table('wallet_accounts')->where('customer_id', $c->id)->where('status', 'active')->get() as $a) {
            $p = \Illuminate\Support\Facades\DB::table('wallet_programs')->find($a->program_id);
            if (! $p || $p->status === 'archived') {
                continue;
            }
            $out[] = ['program' => $p->code, 'name' => $p->name, 'type' => $p->type, 'currency' => $p->currency, 'balance_cents' => $w->balance($a->id), 'available_cents' => $w->available($a->id),
                'secret' => $p->offline_mode !== 'none' && $a->offline_secret ? \Illuminate\Support\Facades\Crypt::decryptString($a->offline_secret) : null,
                'recent' => \Illuminate\Support\Facades\DB::table('wallet_ledger')->where('account_id', $a->id)->orderByDesc('id')->limit(20)->get(['type', 'amount_cents', 'reason', 'created_at'])->map(fn ($x) => ['type' => $x->type, 'cents' => (int) $x->amount_cents, 'reason' => $x->reason, 'at' => $x->created_at])->all()];
        }

        return response()->json(['ok' => true, 'wallets' => $out, 'vapid' => \App\Services\Push\Notifier::vapid()['public'] ?? null]);
    }

    /** POST push/subscribe {subscription} — this phone may receive notifications from the stores. */
    public function pushSubscribe(Request $r): JsonResponse
    {
        $in = $r->validate(['subscription' => ['required', 'array'], 'subscription.endpoint' => ['required', 'url', 'max:600'], 'subscription.keys.p256dh' => ['required', 'string', 'max:200'], 'subscription.keys.auth' => ['required', 'string', 'max:100']]);
        $c = $r->attributes->get('member');
        \Illuminate\Support\Facades\DB::table('member_push_subscriptions')->updateOrInsert(['endpoint_hash' => hash('sha256', $in['subscription']['endpoint'])],
            ['customer_id' => $c->id, 'subscription' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($in['subscription'])), 'updated_at' => now(), 'created_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
