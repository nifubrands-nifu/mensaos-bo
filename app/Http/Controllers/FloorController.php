<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Reservation;
use App\Models\Site;
use App\Models\Venue;
use App\Models\VenueTable;
use App\Models\WaitlistEntry;
use App\Services\BookingService;
use App\Services\FloorPlanService;
use App\Services\GuestMessageService;
use App\Services\WaitlistService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** The floor plan of each venue (live and edit) and the waitlist. */
class FloorController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly FloorPlanService $floor, private readonly WaitlistService $wait) {}

    private function sites(Request $r)
    {
        $ids = $r->user()->siteIds();

        return Site::where('is_active', true)->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('code')->get();
    }

    public function plan(Request $r)
    {
        $u = $r->user();
        $sites = $this->sites($r);
        $site = $sites->firstWhere('id', (int) $r->input('site_id')) ?? $sites->first();
        $site && \App\Services\FloorMirror::ensure($site);
        $venues = $site ? Venue::where('site_id', $site->id)->where('is_active', true)->orderBy('name')->get() : collect();
        $venue = $venues->firstWhere('id', (int) $r->input('venue_id')) ?? $venues->first();
        $locked = \App\Services\FloorMirror::locked($venue);
        $tz = $site?->timezone ?: config('app.timezone');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('date')) ? $r->input('date') : now($tz)->format('Y-m-d');
        $time = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $r->input('time')) ? $r->input('time') : now($tz)->format('H:i');
        $edit = $r->input('mode') === 'edit' && $u->allows('bookings.setup') && ! $locked;
        $at = BookingService::when($site?->id ?? 0, $date, $time);

        return view('banqueting.floor', ['locked' => $locked, 'sites' => $sites, 'site' => $site, 'venues' => $venues, 'venue' => $venue, 'date' => $date, 'time' => $time, 'edit' => $edit, 'canSetup' => $u->allows('bookings.setup'), 'can' => $u->allows('bookings.manage'),
            'tables' => $venue ? $this->floor->snapshot($u, $venue, $at) : [], 'all' => $venue ? VenueTable::where('venue_id', $venue->id)->orderBy('label')->get() : collect(), 'shapes' => FloorPlanService::SHAPES,
            'times' => collect(range(8 * 2, 23 * 2 + 1))->map(fn ($i) => sprintf('%02d:%02d', intdiv($i, 2), ($i % 2) * 30))->all()]);
    }

    public function tableSave(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->floor->saveTable($r->user(), $r->filled('id') ? VenueTable::findOrFail($r->input('id')) : null, $r->all() + ['is_active' => $r->boolean('is_active', true)]);

            return back()->with('ok', 'Table saved.');
        });
    }

    public function tableMove(Request $r, VenueTable $table)
    {
        try {
            $this->floor->moveTable($r->user(), $table, $r->input('x'), $r->input('y'));

            return response()->json(['ok' => true]);
        } catch (ValidationException $e) {
            return response()->json(['error' => collect($e->errors())->flatten()->first()], 422);
        } catch (ApiError $e) {
            return response()->json(['error' => $e->getMessage()], $e->status);
        }
    }

    public function tableDelete(Request $r, VenueTable $table)
    {
        return $this->guard(function () use ($r, $table) {
            $this->floor->deleteTable($r->user(), $table);

            return back()->with('ok', 'Table removed.');
        });
    }

    public function assign(Request $r, Reservation $reservation)
    {
        return $this->guard(function () use ($r, $reservation) {
            $this->floor->assign($r->user(), $reservation, $r->filled('table_id') ? (int) $r->input('table_id') : null, $r->boolean('force'));

            return back()->with('ok', 'Table updated.');
        });
    }

    // ------------------------------------------------------------ waitlist

    public function waitlist(Request $r)
    {
        $siteId = $r->filled('site_id') ? (int) $r->input('site_id') : null;
        $rows = $this->wait->open($r->user(), $siteId);
        $cc = '+254';

        return view('banqueting.waitlist', ['rows' => $rows, 'sites' => $this->sites($r), 'siteId' => $siteId, 'siteMap' => Site::pluck('code', 'id'), 'venues' => Venue::where('is_active', true)->orderBy('name')->get(), 'venueMap' => Venue::pluck('name', 'id'),
            'tables' => VenueTable::where('is_active', true)->orderBy('label')->get(), 'can' => $r->user()->allows('bookings.manage'), 'cc' => $cc, 'phone' => fn ($p) => GuestMessageService::phone((string) $p, $cc),
            'recent' => WaitlistEntry::whereIn('status', ['seated', 'left'])->where('closed_at', '>=', Carbon::now()->subDay())->orderByDesc('closed_at')->limit(10)->get()]);
    }

    public function waitlistAdd(Request $r)
    {
        return $this->guard(function () use ($r) {
            $e = $this->wait->add($r->user(), $r->all());

            return redirect()->route('bq.waitlist')->with('ok', $e->guest_name.' is on the waitlist.');
        });
    }

    public function waitlistAct(Request $r, WaitlistEntry $entry, string $action)
    {
        return $this->guard(function () use ($r, $entry, $action) {
            $this->wait->act($r->user(), $entry, $action, $r->all());

            return back()->with('ok', ['notify' => 'Marked as notified.', 'seat' => 'Seated.', 'left' => 'Removed from the waitlist.'][$action]);
        });
    }
}
