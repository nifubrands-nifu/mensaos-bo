<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\ShiftReprocessService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Corrections: move closed sales to another till shift of the same site, with a preview first. */
class ReprocessController extends Controller
{
    public function __construct(private readonly ShiftReprocessService $svc) {}

    public function show(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->orderBy('name')->get();
        $siteId = (int) $r->input('site', $sites->first()?->id);
        $data = ['sites' => $sites, 'siteId' => $siteId, 'f' => $r->all(), 'results' => null, 'shifts' => [], 'preview' => null, 'canApply' => $u->allows('sales.reprocess'), 'key' => (string) Str::uuid()];
        if ($siteId && $sites->contains('id', $siteId)) {
            $data['shifts'] = $this->svc->shifts($u, $siteId);
            $data['results'] = $this->svc->search($u, $siteId, $r->only(['shift', 'from', 'to', 'order', 'waiter']));
            if ($r->isMethod('post') && $r->input('do') === 'preview') {
                try {
                    $data['preview'] = $this->svc->preview($u, $siteId, (array) $r->input('sales', []), (int) $r->input('to_shift'));
                } catch (ApiError $e) {
                    return back()->withInput()->withErrors(['form' => $e->getMessage()]);
                }
            }
        }

        return view('sales.reprocess', $data);
    }

    public function apply(Request $r)
    {
        $u = $r->user();
        try {
            $res = $this->svc->apply($u, (int) $r->input('site'), (array) $r->input('sales', []), (int) $r->input('to_shift'), (string) $r->input('reason', ''), (string) $r->input('key', ''));
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }
        $msg = "Moved {$res['moved']} sale(s).".($res['skipped'] ? ' Skipped: '.implode(' ', array_slice($res['skipped'], 0, 8)) : '');

        return redirect()->route('sales.reprocess', ['site' => (int) $r->input('site')])->with('ok', $msg);
    }
}
