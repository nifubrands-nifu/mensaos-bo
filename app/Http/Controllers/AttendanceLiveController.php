<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\AttendanceReconService;
use Illuminate\Http\Request;

/** Who is clocked in now and how the day compares with the rota, leave and off days. Refreshes by itself. */
class AttendanceLiveController extends Controller
{
    public function __construct(private readonly AttendanceReconService $svc) {}

    public function index(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->orderBy('name')->get();
        $site = $sites->firstWhere('id', (int) $r->query('site')) ?? $sites->first();
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->query('date')) ? (string) $r->query('date') : null;

        return view('hr.live', ['sites' => $sites, 'site' => $site, 'day' => $site ? $this->svc->day($u, $site, $date) : null]);
    }

    /** The same rows as JSON, for the board to refresh without reloading the page. */
    public function data(Request $r)
    {
        $site = Site::visibleTo($r->user())->findOrFail((int) $r->query('site'));
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->query('date')) ? (string) $r->query('date') : null;

        return response()->json($this->svc->day($r->user(), $site, $date));
    }
}
