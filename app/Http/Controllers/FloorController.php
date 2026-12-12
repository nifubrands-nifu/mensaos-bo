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
