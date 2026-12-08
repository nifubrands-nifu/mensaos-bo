<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\GuestBrandService;
use App\Services\OnlineBookingService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The guest-facing booking pages. No sign-in: protection is rate limits, a honeypot, validation, a final capacity check, and secret manage links. */
class PublicBookingController extends Controller
{
    public function __construct(private readonly OnlineBookingService $svc) {}

    private function site(string $code): Site
    {
        $site = Site::where('code', strtoupper($code))->where('is_active', true)->firstOrFail();
        \App\Services\FloorMirror::ensure($site);   // the areas and tables follow the restaurant's floor plan

        return $site;
    }

    public function form(string $code)
    {
        $site = $this->site($code);
        $s = OnlineBookingService::settings($site);
        abort_unless($s['enabled'], 404);

        return view('public.book', ['brand' => GuestBrandService::forSite($site->id), 'pics' => GuestBrandService::images('site', $site->id), 'site' => $site, 's' => $s, 'today' => now($site->timezone ?: 'UTC')->toDateString(), 'max' => now($site->timezone ?: 'UTC')->addDays($s['max_days_ahead'])->toDateString(), 'key' => bin2hex(random_bytes(12)),
            'areas' => \App\Models\Venue::where('site_id', $site->id)->where('is_active', true)->where('online_bookable', true)->orderBy('name')->get(['id', 'name'])]);
    }

    public function slots(Request $r, string $code)
    {
        $site = $this->site($code);

        return response()->json($this->svc->slots($site, (string) $r->query('date'), (int) $r->query('party'), $this->area($site, $r->query('venue_id')), array_map('intval', array_filter((array) $r->query('table_ids'), 'is_numeric'))))->header('Cache-Control', 'no-store');
    }

    /** The tables of an area with their places on the floor plan and whether each is free at that time. */
    public function floor(Request $r, string $code)
    {
        $site = $this->site($code);

        return response()->json($this->svc->floor($site, (int) $r->query('venue_id'), (string) $r->query('date'), (string) $r->query('time')))->header('Cache-Control', 'no-store');
    }

    /** A picture of the venue (logo, cover or gallery), found by its fingerprint. */
    public function image(string $code, string $sha)
    {
        $site = $this->site($code);
        $img = GuestBrandService::find('site', $site->id, $sha) ?? abort(404);

        return response(base64_decode($img->data), 200, ['Content-Type' => $img->mime, 'Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Only an area the venue offers online; anything else is ignored. */
    private function area(Site $site, mixed $id): ?int
    {
        return $id !== null && $id !== '' && \App\Models\Venue::where('id', (int) $id)->where('site_id', $site->id)->where('is_active', true)->where('online_bookable', true)->exists() ? (int) $id : null;
    }

    /** What a booking would cost to hold, before the guest commits. */
    public function quote(Request $r, string $code)
    {
        $site = $this->site($code);

        return response()->json($this->svc->quote($site, (string) $r->query('date'), (string) $r->query('time'), (int) $r->query('party'), $this->area($site, $r->query('venue_id')), array_map('intval', array_filter((array) $r->query('table_ids'), 'is_numeric'))))->header('Cache-Control', 'no-store');
    }

    public function store(Request $r, string $code)
    {
        $site = $this->site($code);
        if (filled($r->input('website'))) {                                    // honeypot: people never see this field
            return redirect()->route('book.form', $code);
        }
        try {
            $out = $this->svc->book($site, $r->only(['guest_name', 'phone', 'email', 'party_size', 'date', 'time', 'notes', 'key', 'venue_id', 'notify', 'table_ids']));
        } catch (ValidationException $e) {
            throw $e;
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }
        $res = $out['reservation'];
        if ($out['token'] === null) {                                           // the form was sent twice
            return redirect()->route('book.form', $code)->with('ok', 'Your reservation '.$res->number.' is already booked.');
        }

        return redirect()->route('book.manage', [$code, $res->number, $out['token']])->with('fresh', true);
    }

    public function manage(Request $r, string $code, string $number, string $token)
    {
        $site = $this->site($code);
        try {
            $res = $this->svc->find($site, $number, $token);
        } catch (ApiError) {
            abort(404);
        }

        return response()->view('public.manage', ['brand' => GuestBrandService::forSite($site->id), 'pics' => GuestBrandService::images('site', $site->id), 'site' => $site, 'r' => $res, 'token' => $token, 'tz' => $site->timezone ?: 'UTC', 's' => OnlineBookingService::settings($site)])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function cancel(string $code, string $number, string $token)
    {
        $site = $this->site($code);
        try {
            $res = $this->svc->find($site, $number, $token);
            $this->svc->cancelByGuest($site, $res);
        } catch (ApiError $e) {
            return back()->withErrors(['form' => $e->getMessage()]);
        }

        return back()->with('ok', 'Your reservation is cancelled.');
    }
}
